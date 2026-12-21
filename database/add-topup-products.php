<?php
/**
 * Adds the extra products in database/catalog-topup.json to the shop.
 * Safe to run more than once: a product whose name already exists is skipped,
 * nothing is deleted or changed.
 *
 *   php database/add-topup-products.php                      (database/catalog-topup.json)
 *   php database/add-topup-products.php other-file.json      (another list in the database folder)
 *   add --hidden to add them switched off (admin > Products & stock > Hidden)
 */
if (PHP_SAPI !== 'cli') exit('CLI only');
require dirname(__DIR__) . '/config.php';

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => $a[0] !== '-'));
$file = basename($args[0] ?? 'catalog-topup.json');
$active = in_array('--hidden', $argv, true) ? 0 : 1;
$items = json_decode((string)@file_get_contents(__DIR__ . '/' . $file), true);
if (!$items) exit("$file missing or invalid\n");

$added = 0; $skipped = 0; $noPhoto = 0;
foreach ($items as $p) {
    $catId = q_val('SELECT id FROM categories WHERE name = ?', [$p['category']]);
    if (!$catId) {
        q('INSERT INTO categories (name, icon) VALUES (?, ?)', [$p['category'], $p['icon']]);
        $catId = db()->lastInsertId();
    }
    if (q_val('SELECT id FROM products WHERE name = ?', [$p['name']])) { $skipped++; continue; }
    if (!is_file(ROOT_PATH . '/' . $p['image'])) { $noPhoto++; continue; }
    $h = abs(crc32($p['name']));
    q('INSERT INTO products (category_id, name, description, price, stock, image_path, rating, requires_prescription, is_active)
       VALUES (?,?,?,?,?,?,?,?,?)',
      [$catId, $p['name'], $p['description'], $p['price'], 15 + $h % 136, $p['image'], number_format(3.8 + ($h % 13) / 10, 2), (int)$p['rx'], $active]);
    $added++;
}
echo "Added $added, already there $skipped" . ($noPhoto ? ", skipped $noPhoto with no photo file" : '') . "\n";
foreach (q_all('SELECT c.name, COUNT(p.id) n FROM categories c LEFT JOIN products p ON p.category_id = c.id AND p.is_active = 1 GROUP BY c.id ORDER BY n') as $r)
    printf("  %-26s %3d\n", $r['name'], $r['n']);
echo 'Total products: ' . q_val('SELECT COUNT(*) FROM products') . "\n";
