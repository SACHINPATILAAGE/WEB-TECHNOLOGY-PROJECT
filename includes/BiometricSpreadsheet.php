<?php
/**
 * BiometricSpreadsheet.php
 * Self-contained pure-PHP spreadsheet reader & writer for .xlsx, .xls, and .csv.
 *
 * Works on stock PHP/XAMPP even when php_zip (ZipArchive) is disabled,
 * using built-in zlib (gzinflate/gzdeflate) and XML/DOMDocument/SimpleXML.
 */

class BiometricSpreadsheet
{
    /**
     * Read any supported attendance file (.xlsx, .xls, .csv) into a 2D array of rows.
     *
     * @return array{headers: array<int,string>, rows: array<int,array<int,string>>, raw_rows: array<int,array<int,string>>, format: string}
     */
    public static function readFile(string $filePath, string $originalName = ''): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException('Uploaded file could not be read.');
        }

        $ext = strtolower(pathinfo($originalName !== '' ? $originalName : $filePath, PATHINFO_EXTENSION));
        $head = file_get_contents($filePath, false, null, 0, 512) ?: '';

        if ($ext === 'xlsx' || str_starts_with($head, "PK\x03\x04")) {
            $rawRows = self::readXlsx($filePath);
            $format = 'xlsx';
        } elseif ($ext === 'xls') {
            $rawRows = self::readXls($filePath, $head);
            $format = 'xls';
        } elseif ($ext === 'csv' || $ext === 'txt') {
            $rawRows = self::readCsv($filePath);
            $format = 'csv';
        } else {
            throw new RuntimeException('Unsupported file format. Please upload .xlsx, .xls, or .csv.');
        }

        // Remove completely empty rows
        $cleanRows = [];
        foreach ($rawRows as $r) {
            $hasContent = false;
            foreach ($r as $cell) {
                if (trim((string)$cell) !== '') {
                    $hasContent = true;
                    break;
                }
            }
            if ($hasContent) {
                $cleanRows[] = array_map(static fn($v) => trim((string)$v), $r);
            }
        }

        if (count($cleanRows) < 2) {
            throw new RuntimeException('The uploaded file must contain a header row and at least one attendance record.');
        }

        // Find the most likely header row within the first 10 rows (handles machine title banners above headers)
        $headerIdx = self::detectHeaderRowIndex($cleanRows);
        $headers = $cleanRows[$headerIdx];
        $colCount = count($headers);

        // Normalize all data rows to match header column count
        $dataRows = [];
        for ($i = $headerIdx + 1, $n = count($cleanRows); $i < $n; $i++) {
            $row = $cleanRows[$i];
            if (count($row) < $colCount) {
                $row = array_pad($row, $colCount, '');
            } elseif (count($row) > $colCount) {
                // Keep extra columns if header had trailing blanks, expand headers
                for ($c = $colCount; $c < count($row); $c++) {
                    $headers[$c] = 'Column ' . ($c + 1);
                }
                $colCount = count($headers);
            }
            $dataRows[] = $row;
        }

        // Ensure unique non-empty header labels
        foreach ($headers as $idx => $hVal) {
            if ($hVal === '') {
                $headers[$idx] = 'Column ' . ($idx + 1);
            }
        }

        return [
            'headers'  => $headers,
            'rows'     => $dataRows,
            'raw_rows' => $cleanRows,
            'format'   => $format,
        ];
    }

    /**
     * Detect which row is the actual column header row (skips biometric export title banners).
     */
    private static function detectHeaderRowIndex(array $rows): int
    {
        $limit = min(10, count($rows) - 1);
        $keywords = ['student', 'roll', 'id', 'emp', 'code', 'name', 'date', 'time', 'in', 'out', 'punch', 'scan', 'att'];
        $bestIdx = 0;
        $bestScore = -1;

        for ($i = 0; $i < $limit; $i++) {
            $nonEmpty = 0;
            $score = 0;
            foreach ($rows[$i] as $cell) {
                $low = strtolower(trim((string)$cell));
                if ($low === '') {
                    continue;
                }
                $nonEmpty++;
                foreach ($keywords as $kw) {
                    if (str_contains($low, $kw)) {
                        $score += 3;
                        break;
                    }
                }
            }
            if ($nonEmpty >= 2 && $score > $bestScore) {
                $bestScore = $score;
                $bestIdx = $i;
            }
        }

        return $bestScore > 0 ? $bestIdx : 0;
    }

    /**
     * Read CSV with automatic delimiter detection and BOM stripping.
     */
    public static function readCsv(string $filePath): array
    {
        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new RuntimeException('Failed to read CSV file.');
        }
        // Strip UTF-8 BOM
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        // Detect delimiter from first non-empty line
        $lines = preg_split("/\r\n|\n|\r/", $content);
        $firstLine = '';
        foreach ($lines as $ln) {
            if (trim($ln) !== '') {
                $firstLine = $ln;
                break;
            }
        }

        $delimiter = ',';
        $bestCount = substr_count($firstLine, ',');
        foreach ([';', "\t", '|'] as $cand) {
            $cnt = substr_count($firstLine, $cand);
            if ($cnt > $bestCount) {
                $bestCount = $cnt;
                $delimiter = $cand;
            }
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);
        return $rows;
    }

    /**
     * Read XLSX (OpenXML) using ZipArchive if available, else pure-PHP zlib ZIP reader.
     */
    public static function readXlsx(string $filePath): array
    {
        $entries = self::extractZipEntries($filePath);

        if (!isset($entries['xl/workbook.xml'])) {
            throw new RuntimeException('Invalid XLSX file: missing xl/workbook.xml.');
        }

        // 1. Parse Shared Strings
        $sharedStrings = [];
        if (isset($entries['xl/sharedStrings.xml'])) {
            $ssXml = @simplexml_load_string($entries['xl/sharedStrings.xml']);
            if ($ssXml !== false) {
                foreach ($ssXml->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string)$si->t;
                    } elseif (isset($si->r)) {
                        $text = '';
                        foreach ($si->r as $run) {
                            $text .= (string)$run->t;
                        }
                        $sharedStrings[] = $text;
                    } else {
                        $sharedStrings[] = '';
                    }
                }
            }
        }

        // 2. Parse Styles to detect date/time formatted cellXfs
        $dateTimeStyleIndices = self::parseXlsxDateTimeStyles($entries['xl/styles.xml'] ?? '');

        // 3. Locate first worksheet XML path
        $sheetPath = self::resolveFirstSheetPath($entries);
        if (!isset($entries[$sheetPath])) {
            throw new RuntimeException('Invalid XLSX file: worksheet XML not found.');
        }

        $sheetXml = @simplexml_load_string($entries[$sheetPath]);
        if ($sheetXml === false) {
            throw new RuntimeException('Unable to parse XLSX worksheet XML.');
        }

        $rows = [];
        if (!isset($sheetXml->sheetData->row)) {
            return $rows;
        }

        foreach ($sheetXml->sheetData->row as $rowNode) {
            $rowArr = [];
            $fallbackCol = 0;
            foreach ($rowNode->c as $cell) {
                $ref = (string)($cell['r'] ?? '');
                $colIdx = $ref !== '' ? self::colLettersToIndex($ref) : $fallbackCol;
                $fallbackCol = $colIdx + 1;

                while (count($rowArr) < $colIdx) {
                    $rowArr[] = '';
                }

                $type = (string)($cell['t'] ?? '');
                $styleIdx = isset($cell['s']) ? (int)$cell['s'] : -1;
                $val = '';

                if ($type === 's') {
                    $idx = (int)$cell->v;
                    $val = $sharedStrings[$idx] ?? '';
                } elseif ($type === 'inlineStr') {
                    if (isset($cell->is->t)) {
                        $val = (string)$cell->is->t;
                    } elseif (isset($cell->is->r)) {
                        foreach ($cell->is->r as $r) {
                            $val .= (string)$r->t;
                        }
                    }
                } elseif ($type === 'b') {
                    $val = ((string)$cell->v === '1') ? 'TRUE' : 'FALSE';
                } elseif ($type === 'str' || $type === 'e') {
                    $val = (string)$cell->v;
                } else {
                    $rawNum = isset($cell->v) ? (string)$cell->v : '';
                    if ($rawNum !== '' && is_numeric($rawNum) && isset($dateTimeStyleIndices[$styleIdx])) {
                        $val = self::excelSerialToString((float)$rawNum, $dateTimeStyleIndices[$styleIdx]);
                    } else {
                        $val = $rawNum;
                    }
                }

                $rowArr[$colIdx] = $val;
            }
            $rows[] = $rowArr;
        }

        return $rows;
    }

    /**
     * Resolve first worksheet XML path from workbook.xml and workbook.xml.rels.
     */
    private static function resolveFirstSheetPath(array $entries): string
    {
        $wbXml = @simplexml_load_string($entries['xl/workbook.xml']);
        $relMap = [];

        if (isset($entries['xl/_rels/workbook.xml.rels'])) {
            $relXml = @simplexml_load_string($entries['xl/_rels/workbook.xml.rels']);
            if ($relXml !== false) {
                foreach ($relXml->Relationship as $rel) {
                    $id = (string)$rel['Id'];
                    $target = ltrim((string)$rel['Target'], '/');
                    if (!str_starts_with($target, 'xl/')) {
                        $target = 'xl/' . $target;
                    }
                    $relMap[$id] = $target;
                }
            }
        }

        if ($wbXml !== false && isset($wbXml->sheets->sheet[0])) {
            $attrs = $wbXml->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $rId = (string)($attrs['id'] ?? '');
            if ($rId !== '' && isset($relMap[$rId])) {
                return $relMap[$rId];
            }
        }

        if (isset($entries['xl/worksheets/sheet1.xml'])) {
            return 'xl/worksheets/sheet1.xml';
        }

        foreach (array_keys($entries) as $name) {
            if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name)) {
                return $name;
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * Inspect xl/styles.xml and return map of xfIndex => 'date' | 'time' | 'datetime'.
     */
    private static function parseXlsxDateTimeStyles(string $stylesXmlStr): array
    {
        $result = [];
        if ($stylesXmlStr === '') {
            return $result;
        }
        $xml = @simplexml_load_string($stylesXmlStr);
        if ($xml === false) {
            return $result;
        }

        $customFormats = [];
        if (isset($xml->numFmts->numFmt)) {
            foreach ($xml->numFmts->numFmt as $nf) {
                $customFormats[(int)$nf['numFmtId']] = (string)$nf['formatCode'];
            }
        }

        if (isset($xml->cellXfs->xf)) {
            $idx = 0;
            foreach ($xml->cellXfs->xf as $xf) {
                $numFmtId = (int)($xf['numFmtId'] ?? 0);
                $kind = self::classifyExcelNumFmt($numFmtId, $customFormats[$numFmtId] ?? '');
                if ($kind !== null) {
                    $result[$idx] = $kind;
                }
                $idx++;
            }
        }
        return $result;
    }

    private static function classifyExcelNumFmt(int $numFmtId, string $formatCode = ''): ?string
    {
        // Standard built-in Excel date/time format IDs
        if (in_array($numFmtId, [14, 15, 16, 17], true)) {
            return 'date';
        }
        if (in_array($numFmtId, [18, 19, 20, 21, 45, 46, 47], true)) {
            return 'time';
        }
        if ($numFmtId === 22) {
            return 'datetime';
        }
        if ($formatCode !== '') {
            // Strip quoted literals and bracketed colors/locales
            $clean = preg_replace('/"[^"]*"|\[[^\]]*\]/', '', strtolower($formatCode));
            $hasDate = (bool)preg_match('/[dy]|mmmmm|mmm/', $clean);
            $hasTime = (bool)preg_match('/[hs]|am\/pm/', $clean);
            if ($hasDate && $hasTime) return 'datetime';
            if ($hasDate) return 'date';
            if ($hasTime) return 'time';
        }
        return null;
    }

    /**
     * Convert Excel numeric serial date/time to standard string.
     */
    public static function excelSerialToString(float $serial, string $kind = 'datetime', bool $is1904 = false): string
    {
        $baseOffset = $is1904 ? 24107 : 25569;
        // Pure time (0 <= serial < 1)
        if ($kind === 'time' || ($serial >= 0 && $serial < 1)) {
            $frac = $serial - floor($serial);
            $seconds = (int)round($frac * 86400);
            $seconds = $seconds % 86400;
            $h = intdiv($seconds, 3600);
            $m = intdiv($seconds % 3600, 60);
            $s = $seconds % 60;
            return sprintf('%02d:%02d:%02d', $h, $m, $s);
        }

        // Date or DateTime
        $days = (int)floor($serial);
        $frac = $serial - $days;
        // Adjust Excel 1900 leap year bug (day 60 = 1900-02-29 does not exist)
        if (!$is1904 && $days < 60 && $days > 0) {
            $days += 1;
        }
        $unixDate = ($days - $baseOffset) * 86400;
        $dateStr = gmdate('Y-m-d', $unixDate);

        if ($kind === 'date' && $frac < 0.00001) {
            return $dateStr;
        }
        if ($frac >= 0.00001) {
            $seconds = (int)round($frac * 86400) % 86400;
            $h = intdiv($seconds, 3600);
            $m = intdiv($seconds % 3600, 60);
            $s = $seconds % 60;
            return $dateStr . ' ' . sprintf('%02d:%02d:%02d', $h, $m, $s);
        }
        return $dateStr;
    }

    private static function colLettersToIndex(string $cellRef): int
    {
        if (!preg_match('/^([A-Za-z]+)/', $cellRef, $m)) {
            return 0;
        }
        $letters = strtoupper($m[1]);
        $idx = 0;
        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - 64);
        }
        return $idx - 1;
    }

    /**
     * Extract all files from a ZIP archive into [entryName => contents].
     */
    private static function extractZipEntries(string $filePath): array
    {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($filePath) === true) {
                $entries = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    $entries[$name] = $zip->getFromIndex($i);
                }
                $zip->close();
                return $entries;
            }
        }

        // Pure-PHP ZIP parser using Central Directory + gzinflate()
        $data = file_get_contents($filePath);
        if ($data === false || strlen($data) < 22) {
            throw new RuntimeException('Unable to read XLSX archive.');
        }

        // Search backwards for End of Central Directory (PK\x05\x06)
        $searchStart = max(0, strlen($data) - 65557);
        $eocdPos = strrpos($data, "\x50\x4b\x05\x06", $searchStart);
        if ($eocdPos === false) {
            throw new RuntimeException('Invalid XLSX archive (EOCD not found).');
        }

        $eocd = unpack('vdisk/vcdDisk/vdiskEntries/vtotalEntries/VcdSize/VcdOffset/vcommentLen', substr($data, $eocdPos + 4, 18));
        $cdOffset = $eocd['cdOffset'];
        $totalEntries = $eocd['totalEntries'];

        $entries = [];
        $pos = $cdOffset;
        for ($i = 0; $i < $totalEntries; $i++) {
            if (substr($data, $pos, 4) !== "\x50\x4b\x01\x02") {
                break;
            }
            $hdr = unpack(
                'vverMade/vverNeed/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vinternalAttr/VexternalAttr/VlocalOffset',
                substr($data, $pos + 4, 42)
            );
            $name = substr($data, $pos + 46, $hdr['nameLen']);
            $pos += 46 + $hdr['nameLen'] + $hdr['extraLen'] + $hdr['commentLen'];

            if (str_ends_with($name, '/')) {
                continue;
            }

            $lPos = $hdr['localOffset'];
            if (substr($data, $lPos, 4) !== "\x50\x4b\x03\x04") {
                continue;
            }
            $lHdr = unpack('vnameLen/vextraLen', substr($data, $lPos + 26, 4));
            $dataStart = $lPos + 30 + $lHdr['nameLen'] + $lHdr['extraLen'];
            $compData = substr($data, $dataStart, $hdr['compSize']);

            if ($hdr['method'] === 0) {
                $entries[$name] = $compData;
            } elseif ($hdr['method'] === 8) {
                $inflated = @gzinflate($compData);
                if ($inflated !== false) {
                    $entries[$name] = $inflated;
                }
            }
        }

        return $entries;
    }

    /**
     * Read .xls files: supports OLE2 BIFF8 binary, Excel 2003 XML, HTML table exports, or CSV.
     */
    private static function readXls(string $filePath, string $head): array
    {
        // 1. Binary OLE2 Compound File
        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return self::readBiff8Xls($filePath);
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new RuntimeException('Failed to read XLS file.');
        }

        // 2. Excel 2003 SpreadsheetML XML
        if (stripos($content, '<Workbook') !== false && stripos($content, '<Row') !== false) {
            $xml = @simplexml_load_string($content);
            if ($xml !== false) {
                $xml->registerXPathNamespace('ss', 'urn:schemas-microsoft-com:office:spreadsheet');
                $rowNodes = $xml->xpath('//ss:Worksheet[1]//ss:Table//ss:Row') ?: $xml->xpath('//Worksheet[1]//Table//Row');
                $rows = [];
                if ($rowNodes) {
                    foreach ($rowNodes as $rNode) {
                        $rowArr = [];
                        $colIdx = 0;
                        foreach ($rNode->children() as $cell) {
                            $ssAttrs = $cell->attributes('urn:schemas-microsoft-com:office:spreadsheet');
                            if (isset($ssAttrs['Index'])) {
                                $colIdx = (int)$ssAttrs['Index'] - 1;
                            }
                            while (count($rowArr) < $colIdx) {
                                $rowArr[] = '';
                            }
                            $dataText = '';
                            foreach ($cell->children() as $child) {
                                if ($child->getName() === 'Data') {
                                    $dataText = (string)$child;
                                    break;
                                }
                            }
                            $rowArr[$colIdx] = $dataText;
                            $colIdx++;
                        }
                        $rows[] = $rowArr;
                    }
                }
                if (!empty($rows)) {
                    return $rows;
                }
            }
        }

        // 3. HTML table exported as .xls
        if (stripos($content, '<table') !== false) {
            $dom = new DOMDocument();
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="utf-8" ?>' . $content);
            libxml_clear_errors();
            $tables = $dom->getElementsByTagName('table');
            if ($tables->length > 0) {
                $rows = [];
                foreach ($tables->item(0)->getElementsByTagName('tr') as $tr) {
                    $rowArr = [];
                    foreach ($tr->childNodes as $cell) {
                        if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                            $rowArr[] = trim($cell->textContent);
                        }
                    }
                    if (!empty($rowArr)) {
                        $rows[] = $rowArr;
                    }
                }
                if (!empty($rows)) {
                    return $rows;
                }
            }
        }

        // 4. Fallback: delimited text file with .xls extension
        return self::readCsv($filePath);
    }

    /**
     * Pure-PHP OLE2 + BIFF8 (.xls) binary parser.
     */
    private static function readBiff8Xls(string $filePath): array
    {
        $raw = file_get_contents($filePath);
        if ($raw === false || strlen($raw) < 512) {
            throw new RuntimeException('Invalid binary .xls file.');
        }

        $sectorShift = unpack('v', substr($raw, 30, 2))[1];
        $miniShift   = unpack('v', substr($raw, 32, 2))[1];
        $sectorSize  = 1 << $sectorShift;
        $miniSize    = 1 << $miniShift;
        $dirFirstSec = self::u32($raw, 48);
        $miniCutoff  = self::u32($raw, 56);
        $miniFatSec  = self::u32($raw, 60);
        $difatSec    = self::u32($raw, 68);
        $difatCount  = self::u32($raw, 72);

        $readSector = static function (int $sec) use (&$raw, $sectorSize): string {
            $off = ($sec + 1) * $sectorSize;
            return substr($raw, $off, $sectorSize);
        };

        // Build FAT sector list from DIFAT in header (109 entries at offset 76) + DIFAT chain
        $fatSectors = [];
        for ($i = 0; $i < 109; $i++) {
            $s = self::u32($raw, 76 + $i * 4);
            if ($s < 0xFFFFFFFC) {
                $fatSectors[] = $s;
            }
        }
        $curDif = $difatSec;
        for ($d = 0; $d < $difatCount && $curDif < 0xFFFFFFFC; $d++) {
            $buf = $readSector($curDif);
            $perSec = ($sectorSize / 4) - 1;
            for ($i = 0; $i < $perSec; $i++) {
                $s = self::u32($buf, $i * 4);
                if ($s < 0xFFFFFFFC) {
                    $fatSectors[] = $s;
                }
            }
            $curDif = self::u32($buf, $perSec * 4);
        }

        // Load FAT table
        $fat = [];
        foreach ($fatSectors as $fs) {
            $buf = $readSector($fs);
            for ($i = 0, $n = intdiv(strlen($buf), 4); $i < $n; $i++) {
                $fat[] = self::u32($buf, $i * 4);
            }
        }

        $readChain = static function (int $startSec) use (&$fat, $readSector): string {
            $out = '';
            $sec = $startSec;
            $guard = 0;
            while ($sec < 0xFFFFFFFC && $guard++ < 100000) {
                $out .= $readSector($sec);
                $sec = $fat[$sec] ?? 0xFFFFFFFE;
            }
            return $out;
        };

        $dirStream = $readChain($dirFirstSec);
        $rootEntryMiniStart = 0;
        $wbStart = -1;
        $wbSize = 0;

        for ($off = 0, $len = strlen($dirStream); $off + 128 <= $len; $off += 128) {
            $entry = substr($dirStream, $off, 128);
            $nameLen = unpack('v', substr($entry, 64, 2))[1];
            $type = ord($entry[66]);
            if ($type === 0) continue;
            $nameRaw = substr($entry, 0, max(0, $nameLen - 2));
            $name = @iconv('UTF-16LE', 'UTF-8//IGNORE', $nameRaw) ?: '';
            $startSec = self::u32($entry, 116);
            $size = self::u32($entry, 120);

            if ($type === 5) { // Root Entry
                $rootEntryMiniStart = $startSec;
            } elseif (strcasecmp($name, 'Workbook') === 0 || strcasecmp($name, 'Book') === 0) {
                $wbStart = $startSec;
                $wbSize = $size;
            }
        }

        if ($wbStart < 0) {
            throw new RuntimeException('Invalid .xls file: Workbook stream not found.');
        }

        if ($wbSize < $miniCutoff && $miniFatSec < 0xFFFFFFFC) {
            $miniContainer = $readChain($rootEntryMiniStart);
            $miniFatRaw = $readChain($miniFatSec);
            $miniFat = [];
            for ($i = 0, $n = intdiv(strlen($miniFatRaw), 4); $i < $n; $i++) {
                $miniFat[] = self::u32($miniFatRaw, $i * 4);
            }
            $wb = '';
            $sec = $wbStart;
            $guard = 0;
            while ($sec < 0xFFFFFFFC && $guard++ < 100000) {
                $wb .= substr($miniContainer, $sec * $miniSize, $miniSize);
                $sec = $miniFat[$sec] ?? 0xFFFFFFFE;
            }
            $wb = substr($wb, 0, $wbSize);
        } else {
            $wb = substr($readChain($wbStart), 0, $wbSize);
        }

        return self::parseBiff8Workbook($wb);
    }

    private static function parseBiff8Workbook(string $wb): array
    {
        $len = strlen($wb);
        $pos = 0;
        $is1904 = false;
        $formats = [];
        $xfs = [];
        $sst = [];
        $rows = [];
        $bofDepth = 0;
        $inSheet = false;
        $sheetDone = false;
        $lastFormulaCell = null;

        // Collect BIFF records, merging CONTINUE (0x003C) for SST
        $records = [];
        while ($pos + 4 <= $len) {
            $recType = unpack('v', substr($wb, $pos, 2))[1];
            $recLen  = unpack('v', substr($wb, $pos + 2, 2))[1];
            $payload = substr($wb, $pos + 4, $recLen);
            $pos += 4 + $recLen;

            if ($recType === 0x003C && !empty($records)) {
                $lastIdx = count($records) - 1;
                if ($records[$lastIdx]['type'] === 0x00FC) {
                    $records[$lastIdx]['chunks'][] = $payload;
                    continue;
                }
            }
            $records[] = ['type' => $recType, 'data' => $payload, 'chunks' => [$payload]];
        }

        foreach ($records as $rec) {
            $type = $rec['type'];
            $data = $rec['data'];

            if ($type === 0x0809) { // BOF
                $bofDepth++;
                $subType = strlen($data) >= 4 ? unpack('v', substr($data, 2, 2))[1] : 0;
                if ($subType === 0x0010 && !$sheetDone) {
                    $inSheet = true;
                }
                continue;
            }
            if ($type === 0x000A) { // EOF
                if ($inSheet && $bofDepth === 1) {
                    $inSheet = false;
                    $sheetDone = true;
                }
                $bofDepth = max(0, $bofDepth - 1);
                continue;
            }

            if ($type === 0x0022 && strlen($data) >= 2) { // DATEMODE
                $is1904 = unpack('v', substr($data, 0, 2))[1] === 1;
            } elseif ($type === 0x041E && strlen($data) >= 5) { // FORMAT
                $fmtId = unpack('v', substr($data, 0, 2))[1];
                $formats[$fmtId] = self::readBiff8String($data, 2)['text'];
            } elseif ($type === 0x00E0 && strlen($data) >= 4) { // XF
                $fmtId = unpack('v', substr($data, 2, 2))[1];
                $xfs[] = $fmtId;
            } elseif ($type === 0x00FC) { // SST
                $sst = self::parseBiff8Sst($rec['chunks']);
            }

            if (!$inSheet) {
                continue;
            }

            if ($type === 0x00FD && strlen($data) >= 10) { // LABELSST
                $r = unpack('v', substr($data, 0, 2))[1];
                $c = unpack('v', substr($data, 2, 2))[1];
                $idx = self::u32($data, 6);
                $rows[$r][$c] = $sst[$idx] ?? '';
            } elseif (($type === 0x0204 || $type === 0x00D6) && strlen($data) >= 8) { // LABEL / RSTRING
                $r = unpack('v', substr($data, 0, 2))[1];
                $c = unpack('v', substr($data, 2, 2))[1];
                $rows[$r][$c] = self::readBiff8String($data, 6)['text'];
            } elseif ($type === 0x0203 && strlen($data) >= 14) { // NUMBER
                $r  = unpack('v', substr($data, 0, 2))[1];
                $c  = unpack('v', substr($data, 2, 2))[1];
                $xf = unpack('v', substr($data, 4, 2))[1];
                $num = unpack('d', substr($data, 6, 8))[1];
                $rows[$r][$c] = self::formatBiff8Number($num, $xf, $xfs, $formats, $is1904);
            } elseif ($type === 0x027E && strlen($data) >= 10) { // RK
                $r  = unpack('v', substr($data, 0, 2))[1];
                $c  = unpack('v', substr($data, 2, 2))[1];
                $xf = unpack('v', substr($data, 4, 2))[1];
                $rk = self::decodeRk(self::u32($data, 6));
                $rows[$r][$c] = self::formatBiff8Number($rk, $xf, $xfs, $formats, $is1904);
            } elseif ($type === 0x00BD && strlen($data) >= 6) { // MULRK
                $r = unpack('v', substr($data, 0, 2))[1];
                $cFirst = unpack('v', substr($data, 2, 2))[1];
                $nCols = intdiv(strlen($data) - 6, 6);
                for ($i = 0; $i < $nCols; $i++) {
                    $xf = unpack('v', substr($data, 4 + $i * 6, 2))[1];
                    $rk = self::decodeRk(self::u32($data, 6 + $i * 6));
                    $rows[$r][$cFirst + $i] = self::formatBiff8Number($rk, $xf, $xfs, $formats, $is1904);
                }
            } elseif ($type === 0x0006 && strlen($data) >= 14) { // FORMULA cached value
                $r  = unpack('v', substr($data, 0, 2))[1];
                $c  = unpack('v', substr($data, 2, 2))[1];
                $xf = unpack('v', substr($data, 4, 2))[1];
                $lastFormulaCell = [$r, $c];
                $rawVal = substr($data, 6, 8);
                if (ord($rawVal[6]) === 0xFF && ord($rawVal[7]) === 0xFF) {
                    $kind = ord($rawVal[0]);
                    if ($kind === 1) {
                        $rows[$r][$c] = ord($rawVal[2]) ? 'TRUE' : 'FALSE';
                    }
                } else {
                    $num = unpack('d', $rawVal)[1];
                    $rows[$r][$c] = self::formatBiff8Number($num, $xf, $xfs, $formats, $is1904);
                }
            } elseif ($type === 0x0207 && $lastFormulaCell !== null) { // STRING result of FORMULA
                [$r, $c] = $lastFormulaCell;
                $rows[$r][$c] = self::readBiff8String($data, 0)['text'];
                $lastFormulaCell = null;
            }
        }

        if (empty($rows)) {
            return [];
        }
        ksort($rows);
        $out = [];
        foreach ($rows as $rowMap) {
            $maxC = max(array_keys($rowMap));
            $arr = [];
            for ($c = 0; $c <= $maxC; $c++) {
                $arr[] = (string)($rowMap[$c] ?? '');
            }
            $out[] = $arr;
        }
        return $out;
    }

    private static function parseBiff8Sst(array $chunks): array
    {
        $strings = [];
        $chunkIdx = 0;
        $data = $chunks[0] ?? '';
        if (strlen($data) < 8) {
            return $strings;
        }
        $uniqueCount = self::u32($data, 4);
        $pos = 8;

        for ($i = 0; $i < $uniqueCount; $i++) {
            if ($pos >= strlen($data)) {
                $chunkIdx++;
                if (!isset($chunks[$chunkIdx])) break;
                $data = $chunks[$chunkIdx];
                $pos = 0;
            }
            if ($pos + 3 > strlen($data)) break;
            $charCount = unpack('v', substr($data, $pos, 2))[1];
            $flags = ord($data[$pos + 2]);
            $pos += 3;

            $isUnicode = ($flags & 0x01) !== 0;
            $hasExt    = ($flags & 0x04) !== 0;
            $hasRich   = ($flags & 0x08) !== 0;

            $richRuns = 0;
            if ($hasRich) {
                $richRuns = unpack('v', substr($data, $pos, 2))[1];
                $pos += 2;
            }
            $extLen = 0;
            if ($hasExt) {
                $extLen = self::u32($data, $pos);
                $pos += 4;
            }

            $text = '';
            $remChars = $charCount;
            while ($remChars > 0) {
                if ($pos >= strlen($data)) {
                    $chunkIdx++;
                    if (!isset($chunks[$chunkIdx])) break 2;
                    $data = $chunks[$chunkIdx];
                    // CONTINUE starts with 1-byte option flag specifying compression of remaining chars
                    $isUnicode = (ord($data[0]) & 0x01) !== 0;
                    $pos = 1;
                }
                $bytesPerChar = $isUnicode ? 2 : 1;
                $availChars = intdiv(strlen($data) - $pos, $bytesPerChar);
                $take = min($remChars, $availChars);
                if ($take <= 0) break;
                $slice = substr($data, $pos, $take * $bytesPerChar);
                $pos += $take * $bytesPerChar;
                $remChars -= $take;
                $text .= $isUnicode
                    ? (@iconv('UTF-16LE', 'UTF-8//IGNORE', $slice) ?: '')
                    : (@iconv('Windows-1252', 'UTF-8//IGNORE', $slice) ?: $slice);
            }

            $skipBytes = ($richRuns * 4) + $extLen;
            while ($skipBytes > 0) {
                $avail = strlen($data) - $pos;
                if ($avail >= $skipBytes) {
                    $pos += $skipBytes;
                    $skipBytes = 0;
                } else {
                    $skipBytes -= $avail;
                    $chunkIdx++;
                    if (!isset($chunks[$chunkIdx])) break 2;
                    $data = $chunks[$chunkIdx];
                    $pos = 0;
                }
            }

            $strings[] = $text;
        }

        return $strings;
    }

    private static function readBiff8String(string $data, int $offset): array
    {
        if ($offset + 3 > strlen($data)) {
            return ['text' => '', 'next' => strlen($data)];
        }
        $charCount = unpack('v', substr($data, $offset, 2))[1];
        $flags = ord($data[$offset + 2]);
        $isUnicode = ($flags & 0x01) !== 0;
        $byteLen = $charCount * ($isUnicode ? 2 : 1);
        $slice = substr($data, $offset + 3, $byteLen);
        $text = $isUnicode
            ? (@iconv('UTF-16LE', 'UTF-8//IGNORE', $slice) ?: '')
            : (@iconv('Windows-1252', 'UTF-8//IGNORE', $slice) ?: $slice);
        return ['text' => $text, 'next' => $offset + 3 + $byteLen];
    }

    private static function formatBiff8Number(float $num, int $xfIdx, array $xfs, array $formats, bool $is1904): string
    {
        $fmtId = $xfs[$xfIdx] ?? 0;
        $kind = self::classifyExcelNumFmt($fmtId, $formats[$fmtId] ?? '');
        if ($kind !== null) {
            return self::excelSerialToString($num, $kind, $is1904);
        }
        if (abs($num - round($num)) < 1e-9) {
            return (string)(int)round($num);
        }
        return (string)$num;
    }

    private static function decodeRk(int $rk): float
    {
        $isInt = ($rk & 0x02) !== 0;
        $div100 = ($rk & 0x01) !== 0;
        if ($isInt) {
            $val = ($rk >> 2);
            // Sign-extend 30-bit integer
            if ($val & 0x20000000) {
                $val -= 0x40000000;
            }
            $num = (float)$val;
        } else {
            $hi = $rk & 0xFFFFFFFC;
            $packed = pack('VV', 0, $hi);
            $num = unpack('d', $packed)[1];
        }
        return $div100 ? $num / 100.0 : $num;
    }

    private static function u32(string $buf, int $offset): int
    {
        $v = unpack('V', substr($buf, $offset, 4));
        return $v[1];
    }

    // ═══════════════════════════════════════════════════════════════════════════
    // EXPORT / TEMPLATE GENERATION (.xlsx & .csv)
    // ═══════════════════════════════════════════════════════════════════════════

    /**
     * Build a valid .xlsx file in memory and return its binary bytes.
     */
    public static function buildXlsxBytes(array $headers, array $rows, string $sheetName = 'Attendance', ?string $bannerTitle = null): string
    {
        $sheetTitleClean = substr(preg_replace('/[:\\\\\/\?\*\[\]]/', '', $sheetName) ?: 'Sheet1', 0, 31);
        $colCount = max(1, count($headers));

        // Calculate reasonable column widths
        $widths = [];
        foreach ($headers as $i => $h) {
            $widths[$i] = max(12, min(42, strlen((string)$h) + 5));
        }
        foreach ($rows as $row) {
            foreach ($row as $i => $val) {
                $w = strlen((string)$val) + 3;
                if ($w > ($widths[$i] ?? 12)) {
                    $widths[$i] = min(45, $w);
                }
            }
        }

        $colsXml = '<cols>';
        foreach ($widths as $i => $w) {
            $cNum = $i + 1;
            $colsXml .= '<col min="' . $cNum . '" max="' . $cNum . '" width="' . $w . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $sheetRowsXml = '';
        $rowNum = 1;

        if ($bannerTitle !== null && $bannerTitle !== '') {
            $sheetRowsXml .= '<row r="' . $rowNum . '" ht="24" customHeight="1">'
                . '<c r="A' . $rowNum . '" t="inlineStr" s="3"><is><t>' . self::xmlEsc($bannerTitle) . '</t></is></c>'
                . '</row>';
            $rowNum++;
        }

        // Header Row (style 1 = bold white on primary blue/navy)
        $sheetRowsXml .= '<row r="' . $rowNum . '" ht="22" customHeight="1">';
        foreach ($headers as $cIdx => $hText) {
            $ref = self::indexToColLetters($cIdx) . $rowNum;
            $sheetRowsXml .= '<c r="' . $ref . '" t="inlineStr" s="1"><is><t>' . self::xmlEsc((string)$hText) . '</t></is></c>';
        }
        $sheetRowsXml .= '</row>';
        $rowNum++;

        // Data Rows (style 2 = thin bordered cell)
        foreach ($rows as $row) {
            $sheetRowsXml .= '<row r="' . $rowNum . '">';
            for ($cIdx = 0; $cIdx < $colCount; $cIdx++) {
                $val = (string)($row[$cIdx] ?? '');
                $ref = self::indexToColLetters($cIdx) . $rowNum;
                $sheetRowsXml .= '<c r="' . $ref . '" t="inlineStr" s="2"><is><t>' . self::xmlEsc($val) . '</t></is></c>';
            }
            $sheetRowsXml .= '</row>';
            $rowNum++;
        }

        $mergeXml = '';
        if ($bannerTitle !== null && $bannerTitle !== '' && $colCount > 1) {
            $lastCol = self::indexToColLetters($colCount - 1);
            $mergeXml = '<mergeCells count="1"><mergeCell ref="A1:' . $lastCol . '1"/></mergeCells>';
        }

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . self::xmlEsc($sheetTitleClean) . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';

        $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="3">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="13"/><color rgb="FF8A1C17"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0D6EFD"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFF8EB"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FFD0D7DE"/></left><right style="thin"><color rgb="FFD0D7DE"/></right><top style="thin"><color rgb="FFD0D7DE"/></top><bottom style="thin"><color rgb="FFD0D7DE"/></bottom><diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="4">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '</cellXfs>'
            . '</styleSheet>';

        $sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $colsXml
            . '<sheetData>' . $sheetRowsXml . '</sheetData>'
            . $mergeXml
            . '</worksheet>';

        return self::buildZipBytes([
            '[Content_Types].xml'        => $contentTypes,
            '_rels/.rels'                => $rootRels,
            'xl/workbook.xml'            => $workbook,
            'xl/_rels/workbook.xml.rels' => $wbRels,
            'xl/styles.xml'              => $styles,
            'xl/worksheets/sheet1.xml'   => $sheet1,
        ]);
    }

    public static function streamXlsx(string $downloadFilename, array $headers, array $rows, string $sheetName = 'Attendance', ?string $bannerTitle = null): never
    {
        $bytes = self::buildXlsxBytes($headers, $rows, $sheetName, $bannerTitle);
        if (ob_get_length()) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . basename($downloadFilename) . '"');
        header('Content-Length: ' . strlen($bytes));
        header('Cache-Control: max-age=0');
        echo $bytes;
        exit;
    }

    public static function streamCsv(string $downloadFilename, array $headers, array $rows): never
    {
        if (ob_get_length()) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . basename($downloadFilename) . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $headers);
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
        fclose($out);
        exit;
    }

    private static function buildZipBytes(array $files): string
    {
        $localData = '';
        $centralDir = '';
        $offset = 0;

        $dosTime = ((int)date('G') << 11) | ((int)date('i') << 5) | (intdiv((int)date('s'), 2));
        $dosDate = (((int)date('Y') - 1980) << 9) | ((int)date('n') << 5) | (int)date('j');

        foreach ($files as $name => $content) {
            $uncompSize = strlen($content);
            $crc = crc32($content) & 0xFFFFFFFF;
            $comp = gzdeflate($content, 6);
            $compSize = strlen($comp);
            $nameLen = strlen($name);

            $localHdr = "\x50\x4b\x03\x04"
                . pack('vvvvvVVVvv', 20, 0, 8, $dosTime, $dosDate, $crc, $compSize, $uncompSize, $nameLen, 0);
            $localData .= $localHdr . $name . $comp;

            $cdHdr = "\x50\x4b\x01\x02"
                . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, 8, $dosTime, $dosDate, $crc, $compSize, $uncompSize, $nameLen, 0, 0, 0, 0, 0, $offset);
            $centralDir .= $cdHdr . $name;

            $offset += strlen($localHdr) + $nameLen + $compSize;
        }

        $count = count($files);
        $cdSize = strlen($centralDir);
        $eocd = "\x50\x4b\x05\x06"
            . pack('vvvvVVv', 0, 0, $count, $count, $cdSize, $offset, 0);

        return $localData . $centralDir . $eocd;
    }

    private static function indexToColLetters(int $index): string
    {
        $letters = '';
        $n = $index + 1;
        while ($n > 0) {
            $mod = ($n - 1) % 26;
            $letters = chr(65 + $mod) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters;
    }

    private static function xmlEsc(string $str): string
    {
        return htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
