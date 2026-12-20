<?php
/**
 * AI prescription reader (Google Gemini, free tier).
 * Reads the uploaded prescription image/PDF, extracts each medicine with
 * dosage, times and duration, and matches it against the shop's stock.
 * The result is a DRAFT: a pharmacist always reviews and corrects it
 * before anything is approved. Without an API key the pharmacist simply
 * fills the same table manually.
 */

function ai_configured(): bool
{
    return GEMINI_API_KEY !== '';
}

/**
 * Analyse one prescription and store draft items.
 * Returns [ok(bool), message(string)].
 */
function ai_analyze_prescription(int $rxId): array
{
    if (!ai_configured()) {
        return [false, 'AI is not configured — add GEMINI_API_KEY in config.local.php (free at aistudio.google.com/apikey).'];
    }
    $rx = q_one('SELECT * FROM prescriptions WHERE id = ?', [$rxId]);
    if (!$rx) return [false, 'Prescription not found.'];

    require_once __DIR__ . '/storage.php';
    $stored = storage_read($rx['file_path']);
    if (!$stored) return [false, 'Prescription file is missing.'];
    $mime = $stored['mime'] ?: 'image/jpeg';
    if (strlen($stored['data']) > 15 * 1024 * 1024) return [false, 'File too large for analysis.'];

    // The model only reads the document. Matching to stock happens here in PHP
    // (ai_match_product) — sending the whole stock list made requests very slow.
    $products = q_all('SELECT id, name, stock FROM products WHERE is_active = 1');

    $prompt = <<<PROMPT
You are a pharmacy assistant. Read this prescription document carefully.

Extract EVERY medicine prescribed. For each one, work out:
- the medicine name as written (fix obvious spelling only), including the strength if shown
- dosage per intake (e.g. "1 tablet", "2 puffs", "5 ml")
- times of day to take it as 24h HH:MM values (interpret: morning=08:00, noon/afternoon=13:00, evening=19:00, night/bedtime=21:00; "bd/twice daily"=08:00,20:00; "tds/3 times"=08:00,13:00,20:00; "qds/4 times"=06:00,11:00,16:00,21:00; "mane"=08:00; "nocte"=21:00)
- duration in days (e.g. "x 5/7"=5, "1/12"=30, "2 weeks"=14; null if not stated or "continue")
- short instructions (e.g. "after meals", "complete full course")

Respond with ONLY this JSON structure:
{
 "readable": true/false,
 "summary": "1-2 sentence plain-language summary of the prescription (doctor/date if visible, what it treats)",
 "warnings": ["any concerns: unreadable parts, unusual doses, interactions, controlled drugs"],
 "medicines": [
   {"name": "...", "dosage": "...", "times": ["08:00","20:00"], "duration_days": 7, "instructions": "..."}
 ]
}
If the document is not a prescription or is unreadable, set readable=false and explain in summary.
PROMPT;

    $payload = json_encode([
        'contents' => [[
            'parts' => [
                ['inline_data' => ['mime_type' => $mime, 'data' => base64_encode($stored['data'])]],
                ['text' => $prompt],
            ],
        ]],
        'generationConfig' => [
            'response_mime_type' => 'application/json',
            'temperature' => 0.1,
        ],
    ]);

    // Fast model first (answers in a few seconds); the configured model is the fallback.
    @set_time_limit(150);
    $attempts = array_unique([AI_FAST_MODEL, GEMINI_MODEL]);
    $result = null;
    $lastError = 'AI returned an unreadable response — try again.';
    foreach ($attempts as $i => $model) {
        $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model) . ':generateContent?key=' . rawurlencode(GEMINI_API_KEY));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $i === 0 ? 40 : 75,
        ]);
        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($resp === false) { $lastError = 'Could not reach the AI service: ' . $curlErr; continue; }
        $data = json_decode((string)$resp, true);
        if ($http !== 200) {
            $lastError = 'AI service error: ' . mb_strimwidth($data['error']['message'] ?? ('HTTP ' . $http), 0, 200, '…');
            continue;
        }
        $decoded = json_decode($data['candidates'][0]['content']['parts'][0]['text'] ?? '', true);
        if (is_array($decoded)) { $result = $decoded; break; }
    }
    if ($result === null) return [false, $lastError];
    foreach ($result['medicines'] ?? [] as $k => $m) {
        $result['medicines'][$k]['matched_product_id'] = ai_match_product((string)($m['name'] ?? ''), $products);
    }

    // Build the summary (plain text, shown to the pharmacist)
    $summary = trim((string)($result['summary'] ?? ''));
    $warnings = array_filter(array_map('strval', $result['warnings'] ?? []));
    if ($warnings) {
        $summary .= "\n⚠ " . implode("\n⚠ ", $warnings);
    }
    if (empty($result['readable'])) {
        q('UPDATE prescriptions SET ai_summary=?, ai_analyzed_at=NOW() WHERE id=?',
            ['Could not read this document. ' . $summary, $rxId]);
        return [true, 'AI could not read the document — enter the items manually.'];
    }

    // Replace previous draft items
    q('DELETE FROM prescription_items WHERE prescription_id=?', [$rxId]);
    $validIds = array_column($products, 'stock', 'id');
    $count = 0;
    foreach (($result['medicines'] ?? []) as $m) {
        $name = trim((string)($m['name'] ?? ''));
        if ($name === '') continue;
        $pid = (int)($m['matched_product_id'] ?? 0);
        if (!array_key_exists($pid, $validIds)) $pid = 0;
        $times = array_values(array_filter(
            array_map('strval', (array)($m['times'] ?? [])),
            fn($t) => preg_match('/^\d{2}:\d{2}$/', $t)
        ));
        q('INSERT INTO prescription_items
             (prescription_id, product_id, medicine_name, dosage, times, duration_days, instructions, in_stock)
           VALUES (?,?,?,?,?,?,?,?)', [
            $rxId,
            $pid ?: null,
            mb_strimwidth($name, 0, 250),
            mb_strimwidth(trim((string)($m['dosage'] ?? '')), 0, 115) ?: null,
            $times ? implode(',', array_slice($times, 0, 6)) : null,
            isset($m['duration_days']) && $m['duration_days'] !== null ? max(1, min(365, (int)$m['duration_days'])) : null,
            mb_strimwidth(trim((string)($m['instructions'] ?? '')), 0, 250) ?: null,
            $pid && (int)$validIds[$pid] > 0 ? 1 : 0,
        ]);
        $count++;
    }

    q('UPDATE prescriptions SET ai_summary=?, ai_analyzed_at=NOW() WHERE id=?', [$summary ?: null, $rxId]);
    return [true, "AI extracted {$count} medicine" . ($count === 1 ? '' : 's') . ' — please verify each line.'];
}

/**
 * Finds the stocked product that best fits a medicine name read from a prescription.
 * Returns the product id, or 0 when nothing is a reasonable match.
 */
function ai_match_product(string $medicine, array $products): int
{
    $norm = fn(string $t) => trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', ' ', strtolower($t))));
    $generic = ['tablet', 'tablets', 'capsule', 'capsules', 'syrup', 'cream', 'lotion', 'drops', 'with', 'forte', 'plus', 'oral', 'solution', 'suspension', 'ointment'];
    $words = array_values(array_filter(explode(' ', $norm($medicine)),
        fn($w) => strlen($w) >= 4 && !preg_match('/^\d/', $w) && !in_array($w, $generic, true)));
    if (!$words) return 0;
    preg_match('/(\d+(?:\.\d+)?)\s*(mg|mcg|g|ml|iu)\b/i', $medicine, $strength);

    // A word "appears" in a product name if it starts one of its words, or is one spelling slip away.
    $appears = function (string $w, array $nameWords): bool {
        foreach ($nameWords as $pw) {
            if (str_starts_with($pw, $w)) return true;
            if (strlen($pw) >= 5 && abs(strlen($pw) - strlen($w)) <= 1 && levenshtein($pw, $w) <= 1) return true;
        }
        return false;
    };
    // A wrong suggestion is worse than none: the main word must match, names of two or
    // more words need two matching words, and a lone common word ("vitamin") must not
    // fit a crowd of products.
    $need = count($words) === 1 ? 1 : 2;

    $best = 0; $bestScore = 0.0; $candidates = 0;
    foreach ($products as $p) {
        $pn = $norm($p['name']);
        $nameWords = explode(' ', $pn);
        if (!$appears($words[0], $nameWords)) continue;
        $matched = 0;
        foreach ($words as $w) if ($appears($w, $nameWords)) $matched++;
        if ($matched < $need) continue;
        $candidates++;
        $score = 10.0 + 3 * $matched;
        if ($strength && preg_match('/\b' . preg_quote($strength[1], '/') . '\s*' . preg_quote(strtolower($strength[2]), '/') . '\b/', $pn)) $score += 5;
        if ((int)$p['stock'] > 0) $score += 1;
        $score -= strlen($pn) / 200; // prefer the simpler, closer name
        if ($score > $bestScore) { $bestScore = $score; $best = (int)$p['id']; }
    }
    if ($need === 1 && $candidates > 5) return 0;
    return $best;
}
