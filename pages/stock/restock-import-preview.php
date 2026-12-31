<?php
include '../../sessions/session.php';
header('Content-Type: application/json; charset=utf-8');

function restock_import_error($message)
{
    echo json_encode(['status' => 'error', 'message' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    restock_import_error('Metode tidak diizinkan');
}

if (!isset($_FILES['file'])) {
    restock_import_error('Pilih file Excel terlebih dahulu');
}

$file = $_FILES['file'];
if ($file['error'] === UPLOAD_ERR_NO_FILE) {
    restock_import_error('Pilih file Excel terlebih dahulu');
}
if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
    restock_import_error('Ukuran file maksimal 5MB');
}
if ($file['error'] !== UPLOAD_ERR_OK) {
    restock_import_error('File gagal diunggah. Silakan coba kembali.');
}

$extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if (!in_array($extension, ['xlsx', 'xls'], true)) {
    restock_import_error('Format file harus .xlsx atau .xls');
}
if ($file['size'] > 5 * 1024 * 1024) {
    restock_import_error('Ukuran file maksimal 5MB');
}

require '../../vendor/phpoffice/phpexcel/Classes/PHPExcel/IOFactory.php';

try {
    $reader = PHPExcel_IOFactory::createReaderForFile($file['tmp_name']);
    $reader->setReadDataOnly(true);
    $workbook = $reader->load($file['tmp_name']);
} catch (Exception $exception) {
    restock_import_error('File tidak dapat dibaca, pastikan format Excel benar');
}

$rows = $workbook->getActiveSheet()->toArray();
$headerRow = null;
$columns = [];
$headerNames = [
    'product' => ['nama_barang', 'nama barang', 'nama produk', 'produk', 'product_name'],
    'qty' => ['qty', 'jumlah'],
    'price' => ['total_harga', 'total harga', 'total_price'],
];

foreach ($rows as $rowIndex => $row) {
    $normalized = [];
    foreach ($row as $columnIndex => $value) {
        $normalizedValue = strtolower(trim((string)$value));
        foreach ($headerNames as $key => $aliases) {
            if (in_array($normalizedValue, $aliases, true)) {
                $normalized[$key] = $columnIndex;
            }
        }
    }
    if (isset($normalized['product'], $normalized['qty'], $normalized['price'])) {
        $headerRow = $rowIndex;
        $columns = $normalized;
        break;
    }
}

if ($headerRow === null) {
    restock_import_error('Header nama_barang, qty, dan total_harga tidak ditemukan. Gunakan template resmi.');
}

$products = [];
$query = mysqli_query(
    $conn,
    "SELECT id, name, unit FROM products WHERE deleted_at IS NULL AND category <> 'Additional' ORDER BY name ASC"
);
if (!$query) {
    error_log('Restock import product lookup failed: ' . mysqli_error($conn));
    restock_import_error('Daftar produk tidak dapat dimuat');
}
while ($product = mysqli_fetch_assoc($query)) {
    $key = strtolower(trim($product['name']));
    if (!isset($products[$key])) {
        $products[$key] = [];
    }
    $products[$key][] = $product;
}

$items = [];
$errors = [];
for ($index = $headerRow + 1; $index < count($rows); $index++) {
    $row = $rows[$index];
    $rowNumber = $index + 1;
    $name = trim((string)(isset($row[$columns['product']]) ? $row[$columns['product']] : ''));
    $qtyRaw = trim((string)(isset($row[$columns['qty']]) ? $row[$columns['qty']] : ''));
    $priceRaw = trim((string)(isset($row[$columns['price']]) ? $row[$columns['price']] : ''));

    if ($name === '' && $qtyRaw === '' && $priceRaw === '') {
        continue;
    }
    if ($name !== '' && substr($name, 0, 1) === '#') {
        continue;
    }
    if ($name === '') {
        $errors[] = 'Baris ' . $rowNumber . ': nama barang wajib diisi';
        continue;
    }
    if ($qtyRaw === '' || !is_numeric($qtyRaw) || !is_finite((float)$qtyRaw) || (float)$qtyRaw <= 0 || floor((float)$qtyRaw) !== (float)$qtyRaw || (float)$qtyRaw > 2147483647) {
        $errors[] = 'Baris ' . $rowNumber . ': qty harus berupa bilangan bulat lebih dari 0';
        continue;
    }
    if ($priceRaw === '' || !is_numeric($priceRaw) || !is_finite((float)$priceRaw) || (float)$priceRaw < 0 || (float)$priceRaw > 99999999.99) {
        $errors[] = 'Baris ' . $rowNumber . ': total harga harus berupa angka antara 0 dan 99.999.999,99';
        continue;
    }

    $productKey = strtolower($name);
    if (!isset($products[$productKey])) {
        $errors[] = 'Baris ' . $rowNumber . ': produk "' . $name . '" tidak ditemukan';
        continue;
    }
    if (count($products[$productKey]) !== 1) {
        $errors[] = 'Baris ' . $rowNumber . ': nama produk "' . $name . '" cocok dengan lebih dari satu produk';
        continue;
    }

    $product = $products[$productKey][0];
    $items[] = [
        'product_id' => (int)$product['id'],
        'unit' => (string)$product['unit'],
        'qty' => (float)$qtyRaw,
        'total_price' => (float)$priceRaw,
    ];
}

echo json_encode([
    'status' => 'success',
    'items' => $items,
    'errors' => $errors,
]);
exit;
