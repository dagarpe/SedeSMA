<?php
/**
 * Lector y generador ligero sin dependencias para Excel (.xlsx) y CSV.
 * Diseñado para PHP 8 estándar en hosting compartido OVH (usa ZipArchive + SimpleXML).
 */

function col_letters_to_index(string $letters): int
{
    $letters = strtoupper($letters);
    $index = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
    }
    return $index - 1;
}

function index_to_col_letters(int $index): string
{
    $letters = '';
    $n = $index + 1;
    while ($n > 0) {
        $rem = ($n - 1) % 26;
        $letters = chr(65 + $rem) . $letters;
        $n = intdiv($n - 1, 26);
    }
    return $letters;
}

function xml_clean_text(string $value): string
{
    // Elimina caracteres de control no válidos en XML 1.0
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;
    return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function sanitize_spreadsheet_cell(string $value): string
{
    $trimmed = ltrim($value);
    if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '@'], true)) {
        return "'" . $value;
    }
    return $value;
}

/**
 * Lee un archivo CSV (auto-detectando UTF-8/ISO-8859-1 y delimitador ; , o tab).
 * @return array<int, array<int, string>>
 */
function parse_csv_file(string $path): array
{
    $raw = file_get_contents($path);
    if ($raw === false) {
        throw new RuntimeException('No se pudo leer el archivo CSV.');
    }

    // Quitar BOM UTF-8 si existe
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }

    // Convertir desde Windows-1252 / ISO-8859-1 si no es UTF-8 válido
    if (function_exists('mb_check_encoding') && !mb_check_encoding($raw, 'UTF-8')) {
        if (function_exists('mb_convert_encoding')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        } elseif (function_exists('iconv')) {
            $converted = @iconv('Windows-1252', 'UTF-8//IGNORE', $raw);
            if ($converted !== false) {
                $raw = $converted;
            }
        }
    }

    // Detectar delimitador en la primera línea no vacía
    $lines = preg_split('/\R/', $raw, 5) ?: [];
    $sampleLine = '';
    foreach ($lines as $line) {
        if (trim($line) !== '') {
            $sampleLine = $line;
            break;
        }
    }

    $delimiters = [';', ',', "\t"];
    $bestDelimiter = ';';
    $bestCount = -1;
    foreach ($delimiters as $d) {
        $c = substr_count($sampleLine, $d);
        if ($c > $bestCount) {
            $bestCount = $c;
            $bestDelimiter = $d;
        }
    }

    $fh = fopen('php://temp', 'r+');
    if ($fh === false) {
        throw new RuntimeException('Error interno al procesar el CSV.');
    }
    fwrite($fh, $raw);
    rewind($fh);

    $rows = [];
    while (($data = fgetcsv($fh, 0, $bestDelimiter, '"', '')) !== false) {
        if ($data === [null]) {
            continue;
        }
        $rows[] = array_map(fn($v) => trim((string)$v), $data);
    }
    fclose($fh);
    return $rows;
}

/**
 * Lee la primera hoja de un archivo Excel (.xlsx).
 * @return array<int, array<int, string>>
 */
function parse_xlsx_file(string $path): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('La extensión ZipArchive de PHP no está disponible. Sube el archivo en formato CSV.');
    }

    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('El archivo .xlsx no es válido o está dañado.');
    }

    try {
        // 1. Leer tabla de cadenas compartidas (sharedStrings.xml)
        $sharedStrings = [];
        $sharedXmlStr = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXmlStr !== false) {
            $prevErrors = libxml_use_internal_errors(true);
            $sx = simplexml_load_string($sharedXmlStr);
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);

            if ($sx !== false) {
                foreach ($sx->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string)$si->t;
                    } else {
                        $text = '';
                        foreach ($si->r as $run) {
                            $text .= (string)$run->t;
                        }
                        $sharedStrings[] = $text;
                    }
                }
            }
        }

        // 2. Localizar la primera hoja de cálculo
        $sheetPath = 'xl/worksheets/sheet1.xml';
        $workbookStr = $zip->getFromName('xl/workbook.xml');
        $relsStr = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbookStr !== false && $relsStr !== false) {
            $prevErrors = libxml_use_internal_errors(true);
            $wb = simplexml_load_string($workbookStr);
            $rels = simplexml_load_string($relsStr);
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);

            if ($wb !== false && $rels !== false && isset($wb->sheets->sheet[0])) {
                $rAttrs = $wb->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rId = (string)($rAttrs['id'] ?? '');
                if ($rId !== '') {
                    foreach ($rels->Relationship as $rel) {
                        if ((string)$rel['Id'] === $rId) {
                            $target = ltrim((string)$rel['Target'], '/');
                            if (!str_starts_with($target, 'xl/')) {
                                $target = 'xl/' . ltrim($target, './');
                            }
                            if ($zip->locateName($target) !== false) {
                                $sheetPath = $target;
                            }
                            break;
                        }
                    }
                }
            }
        }

        $sheetStr = $zip->getFromName($sheetPath);
        if ($sheetStr === false) {
            throw new RuntimeException('No se encontró ninguna hoja de datos dentro del archivo .xlsx.');
        }

        $prevErrors = libxml_use_internal_errors(true);
        $sheet = simplexml_load_string($sheetStr);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        if ($sheet === false || !isset($sheet->sheetData)) {
            throw new RuntimeException('No se pudo interpretar el contenido de la hoja de Excel.');
        }

        $rows = [];
        foreach ($sheet->sheetData->row as $rowNode) {
            $rowValues = [];
            $maxCol = -1;
            $fallbackCol = 0;

            foreach ($rowNode->c as $cell) {
                $ref = (string)$cell['r'];
                if ($ref !== '' && preg_match('/^([A-Z]+)/i', $ref, $m)) {
                    $colIdx = col_letters_to_index($m[1]);
                } else {
                    $colIdx = $fallbackCol;
                }
                $fallbackCol = $colIdx + 1;

                $type = (string)$cell['t'];
                $val = '';
                if ($type === 's') {
                    $idx = (int)$cell->v;
                    $val = $sharedStrings[$idx] ?? '';
                } elseif ($type === 'inlineStr') {
                    if (isset($cell->is->t)) {
                        $val = (string)$cell->is->t;
                    } elseif (isset($cell->is->r)) {
                        foreach ($cell->is->r as $run) {
                            $val .= (string)$run->t;
                        }
                    }
                } elseif ($type === 'b') {
                    $val = ((string)$cell->v === '1') ? 'Sí' : 'No';
                } else {
                    $val = (string)$cell->v;
                }

                $rowValues[$colIdx] = trim($val);
                if ($colIdx > $maxCol) {
                    $maxCol = $colIdx;
                }
            }

            if ($maxCol >= 0) {
                $denseRow = [];
                for ($c = 0; $c <= $maxCol; $c++) {
                    $denseRow[] = $rowValues[$c] ?? '';
                }
                $rows[] = $denseRow;
            }
        }

        return $rows;
    } finally {
        $zip->close();
    }
}

/**
 * Punto de entrada unificado para leer CSV o XLSX según la extensión.
 * @return array<int, array<int, string>>
 */
function parse_spreadsheet_file(string $tmpPath, string $originalFilename): array
{
    $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
    if ($ext === 'xlsx') {
        return parse_xlsx_file($tmpPath);
    }
    if (in_array($ext, ['csv', 'txt'], true)) {
        return parse_csv_file($tmpPath);
    }
    throw new RuntimeException('Formato no soportado. Sube un archivo Excel (.xlsx) o CSV (.csv).');
}

/**
 * Envía una descarga CSV compatible con Microsoft Excel en español (UTF-8 con BOM y delimitador ;).
 */
function output_csv_download(string $filename, array $headers, array $rows): void
{
    $safeName = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $filename) ?: 'export.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $out = fopen('php://output', 'w');
    if ($out === false) {
        exit;
    }
    // BOM UTF-8 para tildes y ñ en Excel
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers, ';', '"', '');
    foreach ($rows as $row) {
        $safeRow = array_map(fn($v) => sanitize_spreadsheet_cell((string)$v), $row);
        fputcsv($out, $safeRow, ';', '"', '');
    }
    fclose($out);
    exit;
}

/**
 * Genera y envía una descarga Excel (.xlsx) nativa usando ZipArchive.
 */
function output_xlsx_download(string $filename, array $headers, array $rows, string $sheetTitle = 'Informe'): void
{
    if (!class_exists('ZipArchive')) {
        // Fallback automático a CSV si ZipArchive no existiera
        output_csv_download(preg_replace('/\.xlsx$/i', '.csv', $filename), $headers, $rows);
    }

    $safeTitle = preg_replace('/[\\\\\/\?\*\[\]:]/', '', $sheetTitle) ?: 'Informe';
    $safeTitle = substr($safeTitle, 0, 31);

    // Calcular anchos de columna aproximados
    $colWidths = [];
    foreach ($headers as $idx => $h) {
        $colWidths[$idx] = max(12, min(42, strlen((string)$h) + 5));
    }
    foreach (array_slice($rows, 0, 200) as $r) {
        foreach ($r as $idx => $val) {
            $len = strlen((string)$val) + 3;
            if (!isset($colWidths[$idx]) || $len > $colWidths[$idx]) {
                $colWidths[$idx] = min(45, max(12, $len));
            }
        }
    }

    $colsXml = '<cols>';
    foreach ($colWidths as $idx => $width) {
        $cNum = $idx + 1;
        $colsXml .= '<col min="' . $cNum . '" max="' . $cNum . '" width="' . $width . '" customWidth="1"/>';
    }
    $colsXml .= '</cols>';

    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . $colsXml
        . '<sheetData>';

    // Cabecera (fila 1, estilo 1 = negrita con fondo suave)
    $sheetXml .= '<row r="1">';
    foreach ($headers as $colIdx => $val) {
        $ref = index_to_col_letters($colIdx) . '1';
        $sheetXml .= '<c r="' . $ref . '" t="inlineStr" s="1"><is><t>' . xml_clean_text((string)$val) . '</t></is></c>';
    }
    $sheetXml .= '</row>';

    // Filas de datos
    $rowNum = 2;
    foreach ($rows as $row) {
        $sheetXml .= '<row r="' . $rowNum . '">';
        foreach (array_values($row) as $colIdx => $val) {
            $ref = index_to_col_letters($colIdx) . $rowNum;
            if (is_int($val) || is_float($val)) {
                $sheetXml .= '<c r="' . $ref . '"><v>' . $val . '</v></c>';
            } else {
                $safeVal = sanitize_spreadsheet_cell((string)$val);
                $sheetXml .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . xml_clean_text($safeVal) . '</t></is></c>';
            }
        }
        $sheetXml .= '</row>';
        $rowNum++;
    }
    $sheetXml .= '</sheetData></worksheet>';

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
        . '<sheets><sheet name="' . xml_clean_text($safeTitle) . '" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="3">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A8A"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="2">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
        . '</cellXfs>'
        . '</styleSheet>';

    $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_');
    if ($tmpFile === false) {
        output_csv_download(preg_replace('/\.xlsx$/i', '.csv', $filename), $headers, $rows);
    }

    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpFile);
        output_csv_download(preg_replace('/\.xlsx$/i', '.csv', $filename), $headers, $rows);
    }

    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbook);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);
    $zip->addFromString('xl/styles.xml', $styles);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();

    $safeName = preg_replace('/[^a-zA-Z0-9._\-]/', '_', $filename) ?: 'informe.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('Content-Length: ' . filesize($tmpFile));
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    readfile($tmpFile);
    @unlink($tmpFile);
    exit;
}
