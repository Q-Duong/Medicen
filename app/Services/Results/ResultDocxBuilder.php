<?php

namespace App\Services\Results;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Tạo file Word phiếu kết quả cho cả đợt từ 1 mẫu .docx của đơn vị (config/result_templates.php):
 * mỗi người 1 trang (1 section, giữ header/footer, khổ giấy của mẫu), điền trường trộn thư, địa chỉ / ngày,
 * dòng mô tả theo bộ phận, kết luận, đề nghị; bỏ chữ ký nếu chọn "không chữ ký"; bỏ liên kết nguồn trộn thư.
 */
class ResultDocxBuilder
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private DOMDocument $doc;
    private DOMXPath $xp;
    private array $keyCache = [];
    /** Đang làm sạch file mẫu: mọi giá trị của người = ô «khóa» (vd «NAME», «COMPANY», «return_d»). */
    private bool $clean = false;
    /** Đang tạo file mẫu riêng của 1 BS (làm sạch + đổi tên, chữ ký BS). */
    private bool $variant = false;
    /** Nội dung đã sửa chưa ghi vào zip (ZipArchive không đọc lại được file vừa ghi trong cùng lần mở). */
    private ?string $relsXml = null;
    private ?string $ctXml = null;

    /**
     * Làm sạch file mẫu: chạy đúng các bước điền phiếu nhưng giá trị là ô «khóa» → tên, công ty, ngày, mã… của người cũ
     * trong mẫu thành «NAME», «COMPANY»…; ảnh người cũ ('drop_images') xóa hẳn; câu bất thường cũ → câu bình thường ('normal').
     * Khi tạo phiếu, ô «khóa» được thay bằng giá trị của người (bước đầu của fill()).
     */
    public function clean(array $tpl, string $out): void
    {
        $this->clean = true;
        try {
            $ph = ['abnormal' => false, 'findings' => [], 'findings_by_group' => [], 'conclusion' => '', 'recommendation' => '',
                'return_date' => '«return_d»/«return_m»/«return_y»', 'signature' => true];
            $this->build($tpl, [$ph], ['signature' => true], $out);
        } finally {
            $this->clean = false;
        }
    }

    /**
     * File mẫu riêng của 1 BS (thư mục "BS <TÊN>" của đơn vị): từ mẫu gốc đổi tên in + chữ ký chuẩn của BS,
     * hoặc ($tpl['doctor_file'] = true, file = bản có chữ ký) bỏ chữ ký → bản không chữ ký. Giữ ô «khóa».
     */
    public function makeDoctorFile(array $tpl, string $doctor, bool $signature, string $out): void
    {
        $this->clean = $this->variant = true;
        try {
            $ph = ['abnormal' => false, 'findings' => [], 'findings_by_group' => [], 'conclusion' => '', 'recommendation' => '',
                'return_date' => '«return_d»/«return_m»/«return_y»', 'signature' => $signature];
            $this->build($tpl, [$ph], ['signature' => $signature, 'doctor' => $doctor], $out);
        } finally {
            $this->clean = $this->variant = false;
        }
    }

    /**
     * @param array $tpl     cấu hình mẫu
     * @param array $people  mỗi người: mảng giá trị (ResultSheetData::person)
     * @param array $opt     signature (bool), return_date (d/m/Y), company, shot_date, part
     */
    public function build(array $tpl, array $people, array $opt, string $out): void
    {
        $src = storage_path('app/result-templates/' . $tpl['file']);
        if (!is_file($src)) {
            throw new RuntimeException('Không thấy file mẫu: ' . $tpl['file']);
        }
        copy($src, $out);
        $zip = new ZipArchive();
        $zip->open($out);
        $this->relsXml = $this->ctXml = null;

        $this->load($zip->getFromName('word/document.xml'));

        $body = $this->xp->query('/w:document/w:body')->item(0);
        $sect = $this->xp->query('w:sectPr', $body)->item(0);
        $tplNodes = [];
        foreach (iterator_to_array($body->childNodes) as $n) {
            if ($n !== $sect) {
                $tplNodes[] = $n;
            }
        }
        if (!$opt['signature']) {
            $this->removeSignatures($zip, $tplNodes);
        }

        // Bìa: 1 trang cho cả đợt (tên công ty, ngày chụp); in tên: mỗi người 1 trang như phiếu
        if (($tpl['kind'] ?? 'phieu') === 'bia') {
            $people = array_slice(array_values($people), 0, 1);
        }
        foreach (array_values($people) as $i => $p) {
            $nodes = [];
            foreach ($tplNodes as $n) {
                $nodes[] = $body->insertBefore($n->cloneNode(true), $sect);
            }
            $this->fill($nodes, $tpl, $p + $opt);
            $this->syncFallback($nodes);
            if ($i < count($people) - 1 && $sect) {
                $this->sectionBreak($nodes, $sect);
            }
        }
        foreach ($tplNodes as $n) {
            $body->removeChild($n);
        }
        $this->tidy();
        // Chọn BS khác BS của mẫu: đổi tên in và ảnh chữ ký trong phiếu
        // File mẫu riêng của BS (doctor_file) đã đúng tên + chữ ký → không đổi gì
        $swap = null;
        $canSwap = empty($tpl['doctor_file']) && (!$this->clean || $this->variant);
        if ($canSwap && !empty($opt['doctor'])) {
            // Mẫu in tên BS khác (của đơn vị): 'doctor_text' = chữ cần thay, 'doctor_text_to' = mẫu chữ mới có {doctor}
            $from = $tpl['doctor_text'] ?? ResultTemplates::doctorName($tpl['doctor'] ?? '');
            $to = str_replace('{doctor}', ResultTemplates::doctorName($opt['doctor']), $tpl['doctor_text_to'] ?? '{doctor}');
            if ($from !== '' && $to !== '' && $from !== $to) {
                $swap = [$from, $to];
            }
        }
        if ($swap) {
            $this->swapDoctorName(iterator_to_array($this->xp->query('//w:p')), ...$swap);
        }
        // Chữ ký trong mẫu → chữ ký chuẩn của BS ký phiếu (mọi BS cùng khung, to nhỏ như nhau)
        $signer = !empty($opt['doctor']) ? $opt['doctor'] : ($tpl['doctor'] ?? null);
        if ($canSwap && $opt['signature'] && $signer && empty($tpl['keep_signature'])) {   // keep_signature: giữ ảnh chữ ký user đã chỉnh trong mẫu
            $this->swapSignatures($zip, $signer);
        }

        $docXml = $this->doc->saveXML();
        $zip->addFromString('word/document.xml', $docXml);
        // Hình đã bỏ ('drop_images', chữ ký khi không ký): xóa luôn file ảnh trong gói docx (không để phim / mã vạch người cũ nằm ẩn trong file)
        $rels = $this->relsXml ?? $zip->getFromName('word/_rels/document.xml.rels');
        if ($rels !== false && preg_match_all('#<Relationship [^>]*Id="([^"]+)"[^>]*Target="(media/[^"]+)"[^>]*/>#', $rels, $rm, PREG_SET_ORDER)) {
            $otherRels = '';   // header / footer dùng chung ảnh thì giữ
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $nm = $zip->getNameIndex($i);
                if (preg_match('#^word/_rels/.+\.rels$#', $nm) && $nm !== 'word/_rels/document.xml.rels') {
                    $otherRels .= $zip->getFromName($nm);
                }
            }
            foreach ($rm as [$tag, $rid, $target]) {
                if (!preg_match('/r:(embed|id|link)="' . preg_quote($rid, '/') . '"/', $docXml) && !str_contains($otherRels, $target)) {
                    $rels = str_replace($tag, '', $rels);
                    $zip->deleteName('word/' . $target);
                }
            }
            $zip->addFromString('word/_rels/document.xml.rels', $rels);
        } elseif ($this->relsXml !== null) {
            $zip->addFromString('word/_rels/document.xml.rels', $this->relsXml);
        }
        if ($this->ctXml !== null) {
            $zip->addFromString('[Content_Types].xml', $this->ctXml);
        }
        // Header / footer: chữ dùng chung cả đợt (vd tên công ty ở header mẫu 115)
        if ($people) {
            $first = reset($people) + $opt;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (!preg_match('#^word/(header|footer)\d*\.xml$#', $name)) {
                    continue;
                }
                $xml = $zip->getFromName($name);
                if (empty($tpl['header']) && !str_contains($xml, '«') && !$swap) {
                    continue;
                }
                $this->load($xml);
                $paras = iterator_to_array($this->xp->query('//w:p'));
                if (!$this->clean) {
                    $this->fillTokens($paras, $first);
                }
                if ($swap) {
                    $this->swapDoctorName($paras, ...$swap);
                }
                foreach ($tpl['header'] ?? [] as $s) {
                    $val = str_contains($s[1], '{') ? $this->interpolate($s[1], $first) : $this->value($s[1], $first);
                    if ($val !== null) {
                        $this->setLabel($paras, $s[0], $val, $s['mode'] ?? 'after', $s['until'] ?? null, true);
                    }
                }
                $zip->addFromString($name, $this->doc->saveXML());
            }
        }
        // Bỏ liên kết nguồn trộn thư (Word sẽ hỏi chạy lệnh SQL / tìm file Excel cũ khi mở)
        $settings = $zip->getFromName('word/settings.xml');
        if ($settings !== false && str_contains($settings, 'mailMerge')) {
            $zip->addFromString('word/settings.xml', preg_replace('#<w:mailMerge>.*?</w:mailMerge>#s', '', $settings));
        }
        $zip->close();
    }

    /**
     * Khung chữ (text box) được Word lưu 2 bản: mc:Choice (Word 2010+) và mc:Fallback (VML cho Word cũ / phần mềm khác).
     * Chữ đã điền vào bản Choice → chép sang bản Fallback để mở bằng phần mềm nào cũng giống nhau.
     */
    private function syncFallback(array $nodes): void
    {
        foreach ($nodes as $n) {
            if (!$n instanceof DOMElement) {
                continue;
            }
            foreach (iterator_to_array($this->xp->query('.//mc:AlternateContent', $n)) as $ac) {
                $from = iterator_to_array($this->xp->query('mc:Choice//w:txbxContent', $ac));
                $to = iterator_to_array($this->xp->query('mc:Fallback//w:txbxContent', $ac));
                if (!$from || count($from) !== count($to)) {
                    continue;
                }
                foreach ($to as $k => $box) {
                    while ($box->firstChild) {
                        $box->removeChild($box->firstChild);
                    }
                    foreach ($from[$k]->childNodes as $c) {
                        $box->appendChild($c->cloneNode(true));
                    }
                }
            }
        }
    }

    private function load(string $xml): void
    {
        $this->doc = new DOMDocument();
        $this->doc->preserveWhiteSpace = true;
        $this->doc->loadXML($xml, LIBXML_PARSEHUGE);
        $this->xp = new DOMXPath($this->doc);
        foreach ([
            'w' => self::W, 'r' => self::R, 'mc' => 'http://schemas.openxmlformats.org/markup-compatibility/2006',
            'wp' => 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing', 'a' => 'http://schemas.openxmlformats.org/drawingml/2006/main',
            'v' => 'urn:schemas-microsoft-com:vml',
            'wpg' => 'http://schemas.microsoft.com/office/word/2010/wordprocessingGroup', 'pic' => 'http://schemas.openxmlformats.org/drawingml/2006/picture',
        ] as $p => $ns) {
            $this->xp->registerNamespace($p, $ns);
        }
    }

    /** Điền 1 người vào các node vừa chép. */
    private function fill(array $nodes, array $tpl, array $v): void
    {
        $paras = [];
        foreach ($nodes as $n) {
            if ($n instanceof DOMElement) {
                if ($n->localName === 'p') {
                    $paras[] = $n;
                }
                foreach ($this->xp->query('.//w:p', $n) as $p) {
                    $paras[] = $p;
                }
            }
        }

        // 00. Ô «khóa» của mẫu đã làm sạch → giá trị của người
        if (!$this->clean) {
            $this->fillTokens($paras, $v);
        }

        // 0a. Hình của người cũ còn trong mẫu (mã vạch ID, phim X-quang ghép) → xóa
        //     ('drop_images' => ['Picture 2'] = tên hình trong Word, hoặc '#1041087102' = mã số hình khi tên trùng)
        foreach ($tpl['drop_images'] ?? [] as $imgName) {
            $cond = str_starts_with($imgName, '#') ? '@id="' . substr($imgName, 1) . '"' : '@name="' . $imgName . '"';
            foreach ($nodes as $n) {
                if (!$n instanceof DOMElement) {
                    continue;
                }
                foreach (iterator_to_array($this->xp->query('.//wp:docPr[' . $cond . ']', $n)) as $pr) {
                    $holder = $this->xp->query('ancestor::mc:AlternateContent[1]', $pr)->item(0) ?? $this->xp->query('ancestor::w:drawing[1]', $pr)->item(0);
                    $holder?->parentNode?->removeChild($holder);
                }
            }
        }

        // 0. Chữ cố định trong mẫu → giá trị ('replace' => [[chữ cũ hoặc /regex/, 'chữ mới có {company}, {shot_date_dash}…']])
        foreach ($tpl['replace'] ?? [] as [$find, $with]) {
            $new = $this->interpolate($with, $v);
            foreach ($paras as $p) {
                $text = $this->text($p);
                if (str_starts_with($find, '/')) {
                    if (!preg_match($find, $text, $mm, PREG_OFFSET_CAPTURE)) {
                        continue;
                    }
                    $start = mb_strlen(substr($text, 0, $mm[0][1]));
                    $len = mb_strlen($mm[0][0]);
                } elseif (($span = $this->findText($text, $find)) !== null) {
                    [$start, $endAt] = $span;
                    $len = $endAt - $start;
                } else {
                    continue;
                }
                $this->replaceSpan($p, $start, $start + $len, $new);
            }
        }

        // 1. Trường trộn thư (trước đó bỏ trường INCLUDEPICTURE "…{STT}…": ảnh phim theo STT của máy cũ, không có file → Word báo lỗi)
        $merge = $tpl['merge'] ?? [];
        foreach ($paras as $p) {
            $this->dropIncludePicture($p);
            $this->mergeFields($p, $merge, $v);
        }

        // 2. Nhãn: địa chỉ, ngày, mã…
        foreach ($tpl['set'] ?? [] as $s) {
            $val = str_contains($s[1], '{') ? $this->interpolate($s[1], $v) : $this->value($s[1], $v);
            if ($val !== null) {
                $this->setLabel($paras, $s[0], $val, $s['mode'] ?? 'after', $s['until'] ?? null);
            }
        }

        // 2b. Người bình thường: mẫu chép từ phiếu cũ có câu bất thường → ghi lại câu bình thường ('normal' => [[nhãn, chữ, 'mode' =>]])
        if (!$v['abnormal']) {
            foreach ($tpl['normal'] ?? [] as $s) {
                $this->setLabel($paras, $s[0], $s[1], $s['mode'] ?? 'after', $s['until'] ?? null);
            }
        }

        // 3. Người bất thường: dòng mô tả, kết luận, đề nghị
        if ($v['abnormal']) {
            $rows = $tpl['rows'] ?? [];
            $placed = $this->placeFindings($v['findings_by_group'], $rows);
            foreach ($placed as $label => $text) {
                $this->rowLabel = true;
                $this->setLabel($paras, $label, $text, $tpl['row_modes'][$label] ?? $tpl['rows_mode'] ?? 'after');
                $this->rowLabel = false;
            }
            // Chữ chỉ đúng với người bình thường (vd dòng tiếng Anh "Chest X-ray within normal limits.") → bỏ / thay
            foreach ($tpl['abnormal_replace'] ?? [] as [$find, $with]) {
                foreach ($paras as $p) {
                    if (($span = $this->findText($this->text($p), $find)) !== null) {
                        $this->replaceSpan($p, $span[0], $span[1], $this->interpolate($with, $v));
                    }
                }
            }
            $rec = trim((string) $v['recommendation']);
            $concl = $v['conclusion'] !== '' ? $v['conclusion'] : implode('. ', $v['findings']);
            if (empty($tpl['rows']) && $v['findings'] && $v['conclusion'] !== '') {
                // Mẫu chỉ có 1 ô kết quả (không có dòng bộ phận): mô tả + kết luận
                $concl = implode('. ', $v['findings']) . ".\nKết luận: " . $v['conclusion'];
            }
            if ($rec !== '' && empty($tpl['recommendation'])) {
                $concl = rtrim($concl, " .\n") . "\nĐề nghị: " . $rec;   // mẫu không có ô đề nghị: dòng riêng ngay dưới kết luận
            }
            if (!empty($tpl['conclusion']) && ($tpl['conclusion']['mode'] ?? '') === 'replace') {
                // Mẫu không có nhãn kết luận riêng: thay đúng câu kết luận bình thường của mẫu
                foreach ($paras as $p) {
                    if (($span = $this->findText($this->text($p), $tpl['conclusion'][0])) !== null) {
                        $this->replaceSpan($p, $span[0], $span[1], $concl);
                        break;
                    }
                }
            } elseif (!empty($tpl['conclusion'])) {
                $this->setLabel($paras, $tpl['conclusion'][0], $concl, $tpl['conclusion']['mode'] ?? 'after');
            }
            if ($rec !== '' && !empty($tpl['recommendation'])) {
                $this->setLabel($paras, $tpl['recommendation'][0], $rec, $tpl['recommendation']['mode'] ?? 'after');
            }
        }

        // 4. Ngày ký "Ngày 06 tháng 11 năm 2026" → ngày trả kết quả
        if (empty($v['return_date'])) {
            return;
        }
        [$d, $m, $y] = explode('/', $v['return_date']);
        foreach ($paras as $p) {
            $text = $this->text($p);
            if (!preg_match_all('/Ngày\s*(\d{1,2})\s*tháng\s*(\d{1,2})\s*năm\s*(\d{4})/iu', $text, $all, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }
            // Từ cuối lên để vị trí các chỗ trước không đổi (mẫu A5 2 liên có 2 ngày trên 1 dòng)
            foreach (array_reverse($all) as $mm) {
                $parts = [$d, $m, $y];
                $k = 0;
                $new = preg_replace_callback('/\d+/', function () use (&$k, $parts) {
                    return $parts[$k++ % 3];
                }, $mm[0][0]);
                $start = mb_strlen(substr($text, 0, $mm[0][1]));
                $this->replaceSpan($p, $start, $start + mb_strlen($mm[0][0]), $new);
            }
        }
    }

    /** Xếp câu mô tả vào dòng bộ phận của mẫu; nhóm không có dòng riêng → "Ghi nhận khác", không có thì dòng nhu mô phổi. */
    private function placeFindings(array $byGroup, array $rows): array
    {
        $groupRow = [];
        foreach ($rows as $label => $groups) {
            foreach ($groups as $g) {
                $groupRow[$g] ??= $label;
            }
        }
        $fallback = $groupRow['other'] ?? $groupRow['lung'] ?? array_key_first($rows);
        $out = [];
        foreach ($byGroup as $g => $sentences) {
            $label = $groupRow[$g] ?? $fallback;
            if ($label !== null) {
                $out[$label] = array_merge($out[$label] ?? [], $sentences);
            }
        }

        return array_map(fn ($s) => implode('. ', array_unique($s)), $out);
    }

    /**
     * [đầu, cuối) (vị trí ký tự) của $find trong $text, không phân biệt dấu / hoa thường và bỏ qua dấu tổ hợp
     * (mẫu hay gõ sai dấu "THƯƠNG MAI" hoặc dấu rời U+0323 "MẠI" = "MA" + "̣" + "I").
     */
    private function findText(string $text, string $find): ?array
    {
        $map = [];
        $k = '';
        foreach (mb_str_split($text) as $i => $ch) {
            if (preg_match('/^\p{M}$/u', $ch)) {
                continue;
            }
            $k .= $this->norm($ch);
            $map[] = $i;
        }
        $f = $this->norm(preg_replace('/\p{M}/u', '', $find));
        $chars = mb_str_split($text);
        $pos = $f === '' ? false : strpos($k, $f);
        // Bỏ chỗ nằm trong ô «khóa» của mẫu đã làm sạch (vd nhãn "STT" không được khớp ô «stt»)
        while ($pos !== false && str_contains($text, '«')) {
            $before = implode('', array_slice($chars, 0, $map[$pos]));
            $open = mb_strrpos($before, '«');
            if ($open === false || mb_strrpos($before, '»') > $open) {
                break;
            }
            $pos = strpos($k, $f, $pos + 1);
        }
        if ($pos === false) {
            return null;
        }
        $last = $map[$pos + strlen($f) - 1];
        $end = $last + 1;
        while ($end < count($chars) && preg_match('/^\p{M}$/u', $chars[$end])) {
            $end++;
        }

        return [$map[$pos], $end];
    }

    /** "{company} (Ngày {shot_date})" → giá trị của người / đợt. */
    private function interpolate(string $tpl, array $v): string
    {
        return preg_replace_callback('/\{(\w+)\}/u', fn ($m) => (string) $this->value($m[1], $v), $tpl);
    }

    private function value(string $key, array $v): ?string
    {
        if ($this->clean) {
            return '«' . $key . '»';
        }

        return match ($key) {
            'name' => $v['name'],
            'NAME' => mb_strtoupper($v['name'], 'UTF-8'),
            'machine' => $v['machine'],
            'stt' => (string) $v['stt_num'],
            'code' => $v['code'],
            'record' => (string) $v['record'],
            'employee' => (string) $v['employee'],
            'year' => (string) $v['year'],
            'birth' => (string) $v['birth'],
            'gender' => $v['gender'],
            'GENDER' => mb_strtoupper($v['gender'], 'UTF-8'),
            // Mã BN theo danh sách khách (cột Mã BN / Mã hồ sơ); không có danh sách thì để trống (không lấy STT máy)
            'patient_code' => (string) ($v['patient_code'] ?? ''),
            // Tuổi = năm chụp − năm sinh
            'age' => ($y = (int) ($v['year'] ?? 0)) > 1900 && preg_match('#(\d{4})$#', (string) ($v['shot_date'] ?? ''), $ay) ? (string) ((int) $ay[1] - $y) : '',
            'COMPANY' => mb_strtoupper((string) ($v['company'] ?? ''), 'UTF-8'),
            'return_d' => explode('/', (string) ($v['return_date'] ?? '//'))[0],
            'return_m' => explode('/', (string) ($v['return_date'] ?? '//'))[1] ?? '',
            'return_y' => explode('/', (string) ($v['return_date'] ?? '//'))[2] ?? '',
            'shot_y' => preg_match('#(\d{4})$#', (string) ($v['shot_date'] ?? ''), $sy) ? $sy[1] : date('Y'),
            'return_long' => preg_replace('#^(\d+)/(\d+)/(\d+)$#', 'Ngày $1 tháng $2 năm $3', (string) ($v['return_date'] ?? '')),
            default => isset($v[$key]) ? (string) $v[$key] : null,
        };
    }

    /** Tên đầy đủ BS của mẫu → tên BS được chọn (giữ học hàm trước tên, vd "BS CKII: "). */
    private function swapDoctorName(array $paras, string $fromFull, string $toFull): void
    {
        foreach ($paras as $p) {
            for ($guard = 0; $guard < 5 && ($span = $this->findText($this->text($p), $fromFull)) !== null; $guard++) {
                $this->replaceSpan($p, $span[0], $span[1], $toFull);
            }
        }
    }

    /**
     * Ảnh chữ ký trong mẫu (khớp file trong "CHỮ KÝ BÁC SĨ", kể cả "trong-mau") của BS khác → chữ ký BS được chọn
     * (cùng kiểu: có kèm tên in hay chỉ chữ ký), giữ khung ảnh, đổi kích thước theo tỉ lệ ảnh mới.
     */
    private function swapSignatures(ZipArchive $zip, string $to): void
    {
        $sigs = ResultTemplates::signatures();
        $rels = $this->relsXml ?? (string) $zip->getFromName('word/_rels/document.xml.rels');
        preg_match_all('#<Relationship [^>]*/>#', $rels, $all);
        $added = [];
        foreach ($all[0] as $tag) {
            if (!preg_match('/Id="([^"]+)"/', $tag, $mi) || !preg_match('#Target="(media/[^"]+)"#', $tag, $mt)) {
                continue;
            }
            $data = $zip->getFromName('word/' . $mt[1]);
            $sig = $data !== false ? ($sigs[md5($data)] ?? null) : null;
            if (!$sig || $sig['doctor'] === null) {
                continue;
            }
            $std = ResultTemplates::standardSignature($to, $sig['plus']);
            $old = ResultTemplates::inkBox($data);
            $new = $std ? ResultTemplates::inkBox((string) file_get_contents($std)) : null;
            if (!$std || !$old || !$new) {
                continue;
            }
            if (!isset($added[$std])) {
                $media = 'media/chu-ky-' . (count($added) + 1) . '.png';
                $zip->addFromString('word/' . $media, (string) file_get_contents($std));
                $added[$std] = 'rIdChuKy' . (count($added) + 1);
                $rels = str_replace('</Relationships>', '<Relationship Id="' . $added[$std] . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="' . $media . '"/></Relationships>', $rels);
                $this->ensureContentType($zip, 'png');
            }
            $rid = $added[$std];
            // Tỉ lệ nét / khung của ảnh cũ và ảnh chuẩn
            $oldFx = $old[4] / $old[0];
            $oldFy = $old[5] / $old[1];
            $newInk = ResultTemplates::SIG_INK;   // khung chuẩn chung: chữ ký nào cũng cùng khung, nét bị giới hạn cao thì nhỏ lại
            foreach (iterator_to_array($this->xp->query('//a:blip[@r:embed="' . $mi[1] . '"]')) as $blip) {
                $blip->setAttributeNS(self::R, 'r:embed', $rid);
                // Hình trong nhóm (chữ ký + khung tên): khung là a:xfrm của chính hình, không đụng khung cả nhóm
                $inGroup = $this->xp->query('ancestor::pic:pic[parent::wpg:wgp][1]', $blip)->item(0);
                $box = $inGroup ?? $this->xp->query('ancestor::*[self::wp:inline or self::wp:anchor][1]', $blip)->item(0);
                $extent = $box ? $this->xp->query($inGroup ? 'pic:spPr/a:xfrm/a:ext' : 'wp:extent', $box)->item(0) : null;
                if (!$extent instanceof DOMElement) {
                    continue;
                }
                $cx = (int) $extent->getAttribute('cx');
                $cy = (int) $extent->getAttribute('cy');
                if ($cx <= 0 || $cy <= 0) {
                    continue;
                }
                // Giữ độ lớn nét chữ ký như mẫu: diện tích nét cũ = diện tích nét mới; khung mới đúng tỉ lệ chuẩn
                $inkArea = ($cx * $oldFx) * ($cy * $oldFy);
                $nx = (int) round(sqrt($inkArea / $newInk * $new[0] / $new[1]));
                $ny = (int) round($nx * $new[1] / $new[0]);
                // Không lớn hơn khung ảnh cũ (ảnh nằm trong dòng mà cao hơn → đẩy phiếu tràn sang trang sau)
                $fit = min(1, $cx / $nx, $cy / $ny);
                $nx = (int) round($nx * $fit);
                $ny = (int) round($ny * $fit);
                $extent->setAttribute('cx', (string) $nx);
                $extent->setAttribute('cy', (string) $ny);
                foreach ($this->xp->query('.//a:xfrm/a:ext', $box) as $ae) {
                    $ae->setAttribute('cx', (string) $nx);
                    $ae->setAttribute('cy', (string) $ny);
                }
                if ($inGroup) {
                    $off = $this->xp->query('pic:spPr/a:xfrm/a:off', $box)->item(0);
                    if ($off instanceof DOMElement) {
                        $off->setAttribute('x', (string) (int) round((int) $off->getAttribute('x') + $cx * ($old[2] + $old[4] / 2) / $old[0] - $nx / 2));
                        $off->setAttribute('y', (string) (int) round((int) $off->getAttribute('y') + $cy * ($old[3] + $old[5] / 2) / $old[1] - $ny / 2));
                    }
                }
                // Ảnh nổi: dời để tâm chữ ký mới trùng tâm nét chữ ký cũ
                if ($box->localName === 'anchor') {
                    $oldCx = $cx * ($old[2] + $old[4] / 2) / $old[0];
                    $oldCy = $cy * ($old[3] + $old[5] / 2) / $old[1];
                    foreach (['positionH' => [$oldCx, $nx], 'positionV' => [$oldCy, $ny]] as $tagName => [$center, $size]) {
                        $off = $this->xp->query('wp:' . $tagName . '/wp:posOffset', $box)->item(0);
                        if ($off) {
                            $off->nodeValue = (string) (int) round((int) $off->nodeValue + $center - $size / 2);
                        }
                    }
                }
            }
            foreach (iterator_to_array($this->xp->query('//v:imagedata[@r:id="' . $mi[1] . '"]')) as $vi) {
                $vi->setAttributeNS(self::R, 'r:id', $rid);
            }
        }
        $this->relsXml = $rels;
    }

    private function ensureContentType(ZipArchive $zip, string $ext): void
    {
        $ct = $this->ctXml ?? (string) $zip->getFromName('[Content_Types].xml');
        if (!preg_match('/<Default Extension="' . $ext . '"/i', $ct)) {
            $mime = $ext === 'png' ? 'image/png' : 'image/jpeg';
            $this->ctXml = str_replace('</Types>', '<Default Extension="' . $ext . '" ContentType="' . $mime . '"/></Types>', $ct);
        }
    }

    /** «NAME», «COMPANY», «return_d»… trong đoạn → giá trị (từ cuối lên để vị trí phía trước không đổi). */
    private function fillTokens(array $paras, array $v): void
    {
        foreach ($paras as $p) {
            $text = $this->text($p);
            if (!str_contains($text, '«') || !preg_match_all('/«(\w+)»/u', $text, $all, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }
            foreach (array_reverse($all) as $mm) {
                $start = mb_strlen(substr($text, 0, $mm[0][1]));
                $this->replaceSpan($p, $start, $start + mb_strlen($mm[0][0]), (string) $this->value($mm[1][0], $v));
            }
        }
    }

    /** Xóa cả trường INCLUDEPICTURE (kể cả trường con lồng bên trong) của đoạn. */
    private function dropIncludePicture(DOMElement $p): void
    {
        $runs = array_values(array_filter(iterator_to_array($this->xp->query('.//w:r', $p)), fn ($r) => $this->closestP($r) === $p));
        $n = count($runs);
        for ($i = 0; $i < $n; $i++) {
            $fc = $this->xp->query('w:fldChar', $runs[$i])->item(0);
            if (!$fc || $fc->getAttributeNS(self::W, 'fldCharType') !== 'begin') {
                continue;
            }
            // Lệnh của trường = instrText ngay sau begin (tới trường con / separate)
            $instr = '';
            for ($j = $i + 1; $j < $n && !$this->xp->query('w:fldChar', $runs[$j])->length; $j++) {
                $instr .= $this->xp->query('w:instrText', $runs[$j])->item(0)?->textContent ?? '';
            }
            if (!preg_match('/^\s*INCLUDEPICTURE/i', $instr)) {
                continue;
            }
            $depth = 0;
            for ($j = $i; $j < $n; $j++) {
                $t = $this->xp->query('w:fldChar', $runs[$j])->item(0)?->getAttributeNS(self::W, 'fldCharType');
                $depth += $t === 'begin' ? 1 : ($t === 'end' ? -1 : 0);
                $runs[$j]->parentNode?->removeChild($runs[$j]);
                if ($depth === 0) {
                    break;
                }
            }
            $i = $j;
        }
    }

    /** MERGEFIELD (dạng begin/separate/end và fldSimple) → chữ thường, giá trị của người. */
    private function mergeFields(DOMElement $p, array $merge, array $v): void
    {
        foreach (iterator_to_array($this->xp->query('.//w:fldSimple', $p)) as $f) {
            if ($this->closestP($f) !== $p || !preg_match('/MERGEFIELD\s+"?([^\s"\\\\]+)/u', $f->getAttributeNS(self::W, 'instr'), $m)) {
                continue;
            }
            $val = $this->fieldValue($m[1], $merge, $v);
            $runs = iterator_to_array($this->xp->query('w:r', $f));
            foreach ($runs as $r) {
                $f->parentNode->insertBefore($r, $f);
            }
            $this->setRunsText($runs, $val, $f->parentNode, $f);
            $f->parentNode->removeChild($f);
        }

        $state = null;
        $instr = '';
        $codeRuns = $resultRuns = [];
        foreach (iterator_to_array($this->xp->query('.//w:r', $p)) as $r) {
            if ($this->closestP($r) !== $p) {
                continue;
            }
            $fc = $this->xp->query('w:fldChar', $r)->item(0);
            $type = $fc ? $fc->getAttributeNS(self::W, 'fldCharType') : null;
            if ($type === 'begin') {
                $state = 'code';
                $instr = '';
                $codeRuns = [$r];
                $resultRuns = [];
            } elseif ($state && $type === 'separate') {
                $state = 'result';
                $codeRuns[] = $r;
            } elseif ($state && $type === 'end') {
                $codeRuns[] = $r;
                if (preg_match('/^\s*MERGEFIELD\s+"?([^\s"\\\\]+)/u', $instr, $m)) {
                    $val = $this->fieldValue($m[1], $merge, $v);
                    $last = end($codeRuns);
                    $this->setRunsText($resultRuns, $val, $last->parentNode, $last, $codeRuns[0]);
                    foreach ($codeRuns as $c) {
                        $c->parentNode?->removeChild($c);
                    }
                }
                $state = null;
            } elseif ($state === 'code') {
                $codeRuns[] = $r;
                foreach ($this->xp->query('w:instrText', $r) as $t) {
                    $instr .= $t->textContent;
                }
            } elseif ($state === 'result') {
                $resultRuns[] = $r;
            }
        }
    }

    private function fieldValue(string $name, array $merge, array $v): string
    {
        if (isset($merge[$name])) {
            return (string) $this->value($merge[$name], $v);
        }
        $k = preg_replace('/[^A-Z]/', '', ResultText::key($name));

        return (string) $this->value(match (true) {
            in_array($k, ['HT', 'HOTEN', 'HOVATEN', 'NAME', 'PATIENTNAME', 'TEN'], true) => 'name',
            in_array($k, ['NS', 'NAMSINH', 'NGAYSINH'], true) => 'year',
            in_array($k, ['GT', 'GIOITINH', 'PHAI'], true) => 'gender',
            in_array($k, ['STT', 'SID', 'ID'], true) => 'stt',
            in_array($k, ['MHS', 'MAHOSO'], true) => 'record',
            in_array($k, ['MANV', 'MSNV'], true) => 'employee',
            default => 'name',
        }, $v);
    }

    /** Đặt chữ cho các run kết quả của trường (run đầu = giá trị, còn lại rỗng); không có run thì tạo run mới. */
    private function setRunsText(array $runs, string $val, DOMNode $parent, DOMNode $after, ?DOMNode $styleFrom = null): void
    {
        $first = true;
        foreach ($runs as $r) {
            foreach (iterator_to_array($this->xp->query('w:t', $r)) as $t) {
                $this->setT($t, $first ? $val : '');
                $first = false;
            }
        }
        if ($first) {
            $r = $this->doc->createElementNS(self::W, 'w:r');
            $rpr = $styleFrom ? $this->xp->query('w:rPr', $styleFrom)->item(0) : null;
            if ($rpr) {
                $r->appendChild($rpr->cloneNode(true));
            }
            $t = $this->doc->createElementNS(self::W, 'w:t');
            $r->appendChild($t);
            $this->setT($t, $val);
            $parent->insertBefore($r, $after->nextSibling);
        }
    }

    /** Ghi đè phần chữ sau nhãn (trong đoạn / đoạn kế tiếp / ô bảng kế tiếp). */
    /** Đang điền dòng mô tả (rows) — setLabel giữ phần nhãn dài hơn tới dấu ":" */
    private bool $rowLabel = false;

    private function setLabel(array $paras, string $label, string $val, string $mode = 'after', ?string $until = null, bool $all = false): void
    {
        $lk = $this->norm($label);
        foreach ([true, false] as $anchored) {
            foreach ($paras as $i => $p) {
                $text = $this->text($p);
                $k = $this->norm($text);
                // Ô «khóa» của mẫu đã làm sạch không phải nhãn (nhãn "STT" ≠ ô «stt»): che bằng ký tự không khớp chữ nào
                if (str_contains($text, '«') && preg_match_all('/«\w+»/u', $text, $tk, PREG_OFFSET_CAPTURE)) {
                    foreach ($tk[0] as [$tok, $off]) {
                        $k = substr_replace($k, str_repeat('#', mb_strlen($tok)), mb_strlen(substr($text, 0, $off)), mb_strlen($tok));
                    }
                }
                $lead = strlen($k) - strlen(ltrim($k, " \t-•·→*+?"));
                $pos = $anchored ? (substr($k, $lead, strlen($lk)) === $lk ? $lead : false) : strpos($k, $lk);
                if ($pos === false || ($anchored === false && $mode !== 'after')) {
                    continue;
                }
                if ($mode === 'next') {
                    for ($j = $i + 1; $j < count($paras); $j++) {
                        if (trim($this->text($paras[$j])) !== '') {
                            $this->replaceSpan($paras[$j], 0, mb_strlen($this->text($paras[$j])), $val);
                            break;
                        }
                    }
                    if ($all) {
                        continue;
                    }

                    return;
                }
                if ($mode === 'cell') {
                    // Ô giá trị: ô có chữ đầu tiên bên phải (bỏ qua ô trống chen giữa, vd "Tim: | | | Bình thường"),
                    // dừng ở ô nhãn khác ("STT : | | Bộ Phận:"); không có thì ô ngay bên phải
                    $tc = $this->xp->query('ancestor::w:tc[1]', $p)->item(0);
                    $cells = [];
                    for ($next = $tc?->nextSibling; $next; $next = $next->nextSibling) {
                        if ($next instanceof DOMElement && $next->localName === 'tc') {
                            $cells[] = $next;
                        }
                    }
                    $cell = $cells[0] ?? null;
                    foreach ($cells as $c) {
                        $ct = trim($c->textContent);
                        if ($ct === '') {
                            continue;
                        }
                        if (!str_contains($ct, ':')) {
                            $cell = $c;
                        }
                        break;
                    }
                    $ps = $cell ? iterator_to_array($this->xp->query('.//w:p', $cell)) : [];
                    if ($ps) {
                        $target = collect($ps)->first(fn ($x) => trim($this->text($x)) !== '') ?? $ps[0];
                        $this->replaceSpan($target, 0, mb_strlen($this->text($target)), $val);
                        foreach ($ps as $x) {
                            if ($x !== $target && trim($this->text($x)) !== '') {
                                $this->replaceSpan($x, 0, mb_strlen($this->text($x)), '');
                            }
                        }
                    }

                    return;
                }
                if ($mode === 'line') {
                    // Cả dòng (mẫu không có nhãn "bộ phận:", vd "- Trục cột sống trong giới hạn bình thường") → thay từ nhãn tới hết dòng
                    $this->replaceSpan($p, $pos, mb_strlen($text), $val);

                    return;
                }
                // Sau nhãn: bỏ qua ":", dấu chấm dẫn "……", khoảng trắng
                $start = $pos + strlen($lk);
                // Dòng mô tả: nhãn trong mẫu dài hơn nhãn khai báo ("Nhu mô phổi hai bên:" vs "Nhu mô phổi") → giữ phần nhãn còn lại tới dấu ":"
                if ($this->rowLabel && ($c = strpos($k, ':', $start)) !== false && $c - $start <= 40
                    && trim(substr($k, $start, $c - $start)) !== '' && !preg_match('/\d/', substr($k, $start, $c - $start))) {
                    $start = $c + 1;
                }
                while ($start < strlen($k) && str_contains(" \t:;.…-", $k[$start])) {
                    $start++;
                }
                $end = strlen($k);
                if ($until !== null && ($u = strpos($k, $this->norm($until), $start)) !== false) {
                    $end = $u;
                    while ($end > $start && $k[$end - 1] === ' ') {
                        $end--;
                    }
                    $val .= ' ';
                }
                if ($start > 0 && !str_contains(" \t", $k[$start - 1])) {
                    $val = ' ' . $val;
                }
                // $k là bản 1 ký tự / 1 byte của $text → vị trí ký tự giống nhau
                $this->replaceSpan($p, $start, $end, $val);

                return;
            }
        }
    }

    /** Thay đoạn chữ [start, end) (vị trí ký tự) trong đoạn văn bằng $new ("\n" = xuống dòng), giữ định dạng run đầu tiên. */
    private function replaceSpan(DOMElement $p, int $start, int $end, string $new): void
    {
        $pos = 0;
        $done = false;
        foreach ($this->texts($p) as $t) {
            $s = $t->textContent;
            $len = mb_strlen($s);
            $a = max($start - $pos, 0);
            $b = min($end - $pos, $len);
            if ($b > $a || (!$done && $start >= $pos && $start <= $pos + $len && $start === $end)) {
                $before = mb_substr($s, 0, $a);
                $after = mb_substr($s, $b);
                if (!$done) {
                    $this->setT($t, $before . $new . $after);
                    $done = true;
                } else {
                    $this->setT($t, $before . $after);
                }
            }
            $pos += $len;
        }
        if (!$done && $new !== '') {
            // đoạn trống: thêm run mới
            $r = $this->doc->createElementNS(self::W, 'w:r');
            $t = $this->doc->createElementNS(self::W, 'w:t');
            $r->appendChild($t);
            $p->appendChild($r);
            $this->setT($t, $new);
        }
    }

    /** Gán chữ cho w:t; "\n" → w:br trong cùng run. */
    private function setT(DOMElement $t, string $s): void
    {
        $parts = explode("\n", $s);
        $t->nodeValue = '';
        $t->appendChild($this->doc->createTextNode(array_shift($parts)));
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $ref = $t;
        foreach ($parts as $part) {
            $br = $this->doc->createElementNS(self::W, 'w:br');
            $t2 = $this->doc->createElementNS(self::W, 'w:t');
            $t2->appendChild($this->doc->createTextNode($part));
            $t2->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            $ref->parentNode->insertBefore($br, $ref->nextSibling);
            $ref->parentNode->insertBefore($t2, $br->nextSibling);
            $ref = $t2;
        }
    }

    /** Các w:t thuộc trực tiếp đoạn (không tính đoạn lồng trong hộp chữ). */
    private function texts(DOMElement $p): array
    {
        $out = [];
        foreach ($this->xp->query('.//w:t', $p) as $t) {
            if ($this->closestP($t) === $p) {
                $out[] = $t;
            }
        }

        return $out;
    }

    private function text(DOMElement $p): string
    {
        return implode('', array_map(fn ($t) => $t->textContent, $this->texts($p)));
    }

    private function closestP(DOMNode $n): ?DOMNode
    {
        for ($x = $n->parentNode; $x; $x = $x->parentNode) {
            if ($x instanceof DOMElement && $x->localName === 'p' && $x->namespaceURI === self::W) {
                return $x;
            }
        }

        return null;
    }

    /** Mỗi ký tự → 1 byte không dấu, chữ hoa (để vị trí byte = vị trí ký tự). */
    private function norm(string $s): string
    {
        $out = '';
        foreach (mb_str_split($s) as $ch) {
            if (!isset($this->keyCache[$ch])) {
                $k = $ch === '…' ? '…' : ResultText::key($ch);
                $this->keyCache[$ch] = $ch === '…' ? '.' : ($k === '' || strlen($k) !== 1 ? ($ch === "\u{00A0}" || $k === '' ? ' ' : '?') : $k);
            }
            $out .= $this->keyCache[$ch];
        }

        return $out;
    }

    /** Ngắt trang giữa 2 người: section mới (giữ header/footer, khổ giấy). */
    private function sectionBreak(array $nodes, DOMElement $sect): void
    {
        $last = null;
        foreach (array_reverse($nodes) as $n) {
            if ($n instanceof DOMElement && $n->localName === 'p') {
                $last = $n;
                break;
            }
            if ($n instanceof DOMElement) {
                break;
            }
        }
        if (!$last) {
            $last = $this->doc->createElementNS(self::W, 'w:p');
            end($nodes)->parentNode->insertBefore($last, end($nodes)->nextSibling);
        }
        $ppr = $this->xp->query('w:pPr', $last)->item(0);
        if (!$ppr) {
            $ppr = $this->doc->createElementNS(self::W, 'w:pPr');
            $last->insertBefore($ppr, $last->firstChild);
        }
        foreach ($this->xp->query('w:sectPr', $ppr) as $old) {
            $ppr->removeChild($old);
        }
        $s = $sect->cloneNode(true);
        foreach ($this->xp->query('w:type', $s) as $old) {
            $s->removeChild($old);
        }
        $ppr->appendChild($s);
    }

    /** Bỏ ảnh chữ ký bác sĩ (so ảnh trong mẫu với thư mục chữ ký). */
    private function removeSignatures(ZipArchive $zip, array $nodes): void
    {
        $hashes = ResultTemplates::signatures();
        $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
        preg_match_all('/<Relationship [^>]*Id="([^"]+)"[^>]*Target="(media\/[^"]+)"/', $rels, $m, PREG_SET_ORDER);
        preg_match_all('/<Relationship [^>]*Target="(media\/[^"]+)"[^>]*Id="([^"]+)"/', $rels, $m2, PREG_SET_ORDER);
        $ids = [];
        foreach (array_merge($m, array_map(fn ($x) => [$x[0], $x[2], $x[1]], $m2)) as $x) {
            $data = $zip->getFromName('word/' . $x[2]);
            if ($data !== false && isset($hashes[md5($data)])) {
                $ids[$x[1]] = true;
            }
        }
        foreach ($nodes as $n) {
            if (!$n instanceof DOMElement) {
                continue;
            }
            foreach (iterator_to_array($this->xp->query('.//a:blip|.//v:imagedata', $n)) as $img) {
                $id = $img->getAttributeNS(self::R, 'embed') ?: $img->getAttributeNS(self::R, 'id');
                if (isset($ids[$id])) {
                    // Chỉ bỏ hình (cùng run có thể có chữ, vd tên BS ngay sau chữ ký)
                    // Hình nằm trong nhóm (chữ ký + khung tên BS) → chỉ bỏ hình đó trong nhóm
                    // Hình bọc trong mc:AlternateContent (Choice + Fallback) → bỏ cả khối; hình nằm TRONG ô chữ (ô chữ mới bọc AlternateContent,
                    // vd Timec cả thân phiếu là 1 ô chữ) → chỉ bỏ hình, không bỏ ô chữ
                    $own = $this->xp->query('ancestor::*[self::w:drawing or self::w:pict][1]', $img)->item(0);   // gần nhất
                    $holder = $this->xp->query('ancestor::pic:pic[parent::wpg:wgp][1] | ancestor::v:shape[parent::v:group][1]', $img)->item(0)
                        ?? ($own && in_array($own->parentNode?->localName, ['Choice', 'Fallback'], true) ? $own->parentNode->parentNode : $own);
                    $holder?->parentNode?->removeChild($holder);
                }
            }
        }
    }

    /** Id hình không trùng, bỏ đánh dấu không cần (bookmark, paraId) để Word không báo lỗi file. */
    private function tidy(): void
    {
        $id = 1;
        foreach ($this->xp->query('//wp:docPr') as $d) {
            $d->setAttribute('id', (string) $id++);
        }
        foreach (iterator_to_array($this->xp->query('//w:bookmarkStart|//w:bookmarkEnd|//w:proofErr')) as $b) {
            $b->parentNode->removeChild($b);
        }
        foreach ($this->xp->query('//*[@*[local-name()="paraId" or local-name()="textId"]]') as $e) {
            foreach (['paraId', 'textId'] as $a) {
                $e->removeAttributeNS('http://schemas.microsoft.com/office/word/2010/wordml', $a);
            }
        }
    }
}
