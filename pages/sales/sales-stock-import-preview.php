<?php
include '../../sessions/session.php';
header('Content-Type: application/json; charset=utf-8');

function sales_stock_import_error($message)
{
    echo json_encode(['status' => 'error', 'message' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sales_stock_import_error('Metode tidak diizinkan');
}
if (!isset($_FILES['file'])) {
    sales_stock_import_error('Pilih file Excel terlebih dahulu');
}

$file = $_FILES['file'];
if ($file['error'] === UPLOAD_ERR_NO_FILE) {
    sales_stock_import_error('Pilih file Excel terlebih dahulu');
}
if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
    sales_stock_import_error('Ukuran file maksimal 5MB');
}
if ($file['error'] !== UPLOAD_ERR_OK) {
    sales_stock_import_error('File gagal diunggah. Silakan coba kembali.');
}

$extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if (!in_array($extension, ['xlsx', 'xls'], true)) {
    sales_stock_import_error('Format file harus .xlsx atau .xls');
}
if ($file['size'] > 5 * 1024 * 1024) {
    sales_stock_import_error('Ukuran file maksimal 5MB');
}

require '../../vendor/phpoffice/phpexcel/Classes/PHPExcel/IOFactory.php';

try {
    $reader = PHPExcel_IOFactory::createReaderForFile($file['tmp_name']);
    $reader->setReadDataOnly(true);
    $workbook = $reader->load($file['tmp_name']);
} catch (Exception $exception) {
    sales_stock_import_error('File tidak dapat dibaca, pastikan format Excel benar');
}

$rows = $workbook->getActiveSheet()->toArray();
$headerRow = null;
$columns = [];
$headerNames = [
    'product' => ['produk', 'nama_produk', 'nama produk', 'nama_barang', 'product_name'],
    'qty' => ['qty', 'jumlah'],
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
    if (isset($normalized['product'], $normalized['qty'])) {
        $headerRow = $rowIndex;
        $columns = $normalized;
        break;
    }
}

if ($headerRow === null) {
    sales_stock_import_error('Header produk dan qty tidak ditemukan. Gunakan template resmi.');
}

$products = [];
$query = mysqli_query(
    $conn,
    "SELECT id, name FROM products WHERE category != 'additional' AND deleted_at IS NULL ORDER BY name ASC"
);
if (!$query) {
    error_log('Sales stock import product lookup failed: ' . mysqli_error($conn));
    sales_stock_import_error('Daftar produk tidak dapat dimuat');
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

    if ($name === '' && $qtyRaw === '') {
        continue;
    }
    if ($name !== '' && substr($name, 0, 1) === '#') {
        continue;
    }
    if ($name === '') {
        $errors[] = 'Baris ' . $rowNumber . ': nama produk wajib diisi';
        continue;
    }
    if ($qtyRaw === '' || !is_numeric($qtyRaw) || !is_finite((float)$qtyRaw) ||
        (float)$qtyRaw <= 0 || floor((float)$qtyRaw) !== (float)$qtyRaw ||
        (float)$qtyRaw > 2147483647) {
        $errors[] = 'Baris ' . $rowNumber . ': qty harus berupa bilangan bulat lebih dari 0';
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

    $items[] = [
        'product_id' => (int)$products[$productKey][0]['id'],
        'qty' => (int)$qtyRaw,
    ];
}

echo json_encode([
    'status' => 'success',
    'items' => $items,
    'errors' => $errors,
]);
exit;
