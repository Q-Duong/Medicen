<?php

namespace App\Services\Results;

use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * File biên bản bàn giao (bảng thống kê X-quang tháng) của một đơn vị: mỗi lần bàn giao = 1 sheet tên "d-m-Y",
 * theo mẫu storage/app/result-templates/BIÊN BẢN BÀN GIAO/MẪU BIÊN BẢN BÀN GIAO.xlsx
 * (tiêu đề công ty, "BẢNG THỐNG KÊ XQUANG THÁNG mm/yyyy", bảng STT · Ngày · Đơn vị hợp tác · Tên Công ty · Số cas · Ghi chú, TỔNG, ngày lập, người lập).
 */
class HandoverSheetBuilder
{
    public const TEMPLATE = 'BIÊN BẢN BÀN GIAO/MẪU BIÊN BẢN BÀN GIAO.xlsx';

    /** @param iterable<\App\Models\ResultHandover> $handovers */
    public function build(iterable $handovers, string $out): void
    {
        $path = storage_path('app/result-templates/' . self::TEMPLATE);
        if (!is_file($path)) {
            throw new RuntimeException('Không thấy mẫu biên bản bàn giao: ' . self::TEMPLATE);
        }
        $book = IOFactory::load($path);
        $tpl = $book->getSheet(0);
        $titles = [];
        foreach ($handovers as $h) {
            $sheet = $tpl->copy();
            $title = $h->handover_date->format('j-n-Y');
            $k = 2;
            while (in_array($title, $titles, true)) {
                $title = $h->handover_date->format('j-n-Y') . ' (' . $k++ . ')';
            }
            $titles[] = $title;
            $sheet->setTitle($title);
            $book->addSheet($sheet);
            $this->fill($sheet, $h);
        }
        if (!$titles) {
            throw new RuntimeException('Chưa có lần bàn giao nào.');
        }
        $book->removeSheetByIndex(0);
        $book->setActiveSheetIndex($book->getSheetCount() - 1);
        IOFactory::createWriter($book, 'Xlsx')->save($out);
    }

    private function fill(Worksheet $s, $h): void
    {
        // Mẫu: dữ liệu dòng 11–12, dòng 13 TỔNG, 14 ngày lập, 15 người nhận / người lập, 18 tên người lập
        $first = 11;
        $tplRows = 2;
        $rows = array_values($h->rows);
        $n = max(1, count($rows));
        if ($n > $tplRows) {
            $s->insertNewRowBefore($first + $tplRows, $n - $tplRows);
        } elseif ($n < $tplRows) {
            $s->removeRow($first + $n, $tplRows - $n);
        }
        $shift = $n - $tplRows;

        [$y, $m] = explode('-', $h->month);
        $s->setCellValue('A7', 'BẢNG THỐNG KÊ  XQUANG  THÁNG ' . $m . '/' . $y);

        foreach ($rows as $i => $r) {
            $row = $first + $i;
            $s->setCellValue('A' . $row, $i + 1);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r['date'])) {
                $s->setCellValue('B' . $row, ExcelDate::PHPToExcel(Carbon::parse($r['date'])->startOfDay()));
                $s->getStyle('B' . $row)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            } else {
                $s->setCellValueExplicit('B' . $row, (string) $r['date'], 's');
            }
            $s->setCellValueExplicit('C' . $row, $h->unit_label, 's');
            $s->setCellValueExplicit('D' . $row, (string) $r['company'], 's');
            $s->setCellValue('E' . $row, (int) $r['cases']);
            $s->setCellValueExplicit('F' . $row, (string) ($r['note'] ?? ''), 's');
            $s->getStyle('D' . $row)->getAlignment()->setWrapText(true);
            if (mb_strlen((string) $r['company']) > 45) {
                $s->getRowDimension($row)->setRowHeight(15 * (int) ceil(mb_strlen((string) $r['company']) / 45) + 4);
            }
        }
        $total = 13 + $shift;
        $s->setCellValue('E' . $total, '=SUM(E' . $first . ':E' . ($first + $n - 1) . ')');

        $d = $h->handover_date;
        $s->setCellValue('B' . (14 + $shift), 'Ngày    tháng     năm ' . $d->year);
        $s->setCellValue('E' . (14 + $shift), 'Ngày  ' . $d->format('d') . '  tháng ' . $d->format('m') . ' năm ' . $d->year);
        if ($h->prepared_by) {
            $s->setCellValue('E' . (18 + $shift), $h->prepared_by);
        }
        // Ảnh chữ ký người lập (mẫu đặt ở E15) tự dời theo dòng thêm / bớt (insertNewRowBefore / removeRow)
        $s->setSelectedCell('A1');
    }
}
