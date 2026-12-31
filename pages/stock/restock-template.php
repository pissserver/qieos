<?php
include '../../sessions/session.php';

require '../../vendor/phpoffice/phpexcel/Classes/PHPExcel.php';
require '../../vendor/phpoffice/phpexcel/Classes/PHPExcel/IOFactory.php';

$excel = new PHPExcel();
$excel->getProperties()->setCreator('Qieos')->setTitle('Template Import Daftar Belanja');

$sheet = $excel->setActiveSheetIndex(0);
$sheet->setTitle('Daftar Belanja');
$sheet->getColumnDimension('A')->setWidth(38);
$sheet->getColumnDimension('B')->setWidth(16);
$sheet->getColumnDimension('C')->setWidth(22);

$sheet->mergeCells('A1:C1');
$sheet->setCellValue('A1', 'TEMPLATE IMPORT DAFTAR BELANJA');
$sheet->getStyle('A1')->applyFromArray([
    'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '1E1B4B']],
]);
$sheet->mergeCells('A2:C2');
$sheet->setCellValue('A2', 'Isi data mulai baris 5. Jangan mengubah atau menghapus header pada baris 4.');
$sheet->mergeCells('A3:C3');
$sheet->setCellValue('A3', 'Nama barang harus sama dengan nama produk di Qieos. Baris dengan nama diawali # akan dilewati.');
$sheet->getStyle('A2:C3')->applyFromArray([
    'font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => '64748B']],
]);

$headers = ['nama_barang', 'qty', 'total_harga'];
foreach ($headers as $index => $header) {
    $sheet->setCellValueByColumnAndRow($index, 4, $header);
}
$sheet->getStyle('A4:C4')->applyFromArray([
    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
    'fill' => ['type' => PHPExcel_Style_Fill::FILL_SOLID, 'color' => ['rgb' => '4F46E5']],
    'alignment' => ['horizontal' => PHPExcel_Style_Alignment::HORIZONTAL_CENTER],
    'borders' => ['allborders' => ['style' => PHPExcel_Style_Border::BORDER_THIN]],
]);

$sheet->setCellValue('A5', '#contoh: Kopi Susu (baris ini dilewati)');
$sheet->setCellValue('B5', 10);
$sheet->setCellValue('C5', 150000);
$sheet->getStyle('A5:C5')->applyFromArray([
    'font' => ['italic' => true, 'color' => ['rgb' => '94A3B8']],
    'borders' => ['allborders' => ['style' => PHPExcel_Style_Border::BORDER_DOTTED]],
]);

for ($row = 6; $row <= 45; $row++) {
    $sheet->getStyle("A$row:C$row")->applyFromArray([
        'borders' => ['allborders' => [
            'style' => PHPExcel_Style_Border::BORDER_THIN,
            'color' => ['rgb' => 'E2E8F0'],
        ]],
    ]);
}
$sheet->getStyle('A4:C45')->getAlignment()->setVertical(PHPExcel_Style_Alignment::VERTICAL_CENTER);
$sheet->getStyle('B5:C45')->getAlignment()->setHorizontal(PHPExcel_Style_Alignment::HORIZONTAL_RIGHT);

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="Template Import Daftar Belanja.xlsx"');
header('Cache-Control: max-age=0');

$writer = PHPExcel_IOFactory::createWriter($excel, 'Excel2007');
$writer->save('php://output');
exit;
