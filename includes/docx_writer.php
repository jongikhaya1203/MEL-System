<?php
/**
 * Minimal Word (.docx) writer — ZipArchive and hand-written WordprocessingML, no library.
 *
 * A4 portrait document with headings (Heading 1-3, so Word's navigation pane and table of contents work),
 * paragraphs with formatted runs, bulleted / numbered lists, shaded call-outs, tables with cell shading,
 * page breaks and a footer with page numbers. Sizes: table widths in cm, font sizes in points,
 * colours as 6-digit hex without '#'.
 *
 *   $d = new DocxWriter('Title', 'Footer text');
 *   $d->heading('Section', 1);
 *   $d->para([['Bold lead. ', ['bold' => true]], ['Body text.', []]]);
 *   $d->table([4, 3], [['A', 'B'], ['1', '2']]);
 *   $d->send('report.docx');
 */
class DocxWriter
{
    public const FONT = 'Calibri';
    /** Text width of the page between margins, cm (A4 21 cm − 2 × 1.8 cm). */
    public const TEXT_CM = 17.4;

    private string $body = '';
    private int $lists = 0;

    public function __construct(private string $title = 'Document', private string $footer = '', private string $author = '')
    {
    }

    public function heading(string $text, int $level = 1): self
    {
        $this->body .= '<w:p><w:pPr><w:pStyle w:val="Heading' . $level . '"/></w:pPr>' . self::run($text, []) . '</w:p>';
        return $this;
    }

    /**
     * A paragraph. $text: a string, or runs [[text, opts], ...]. Run opts: bold, italic, color, size, font.
     * Paragraph opts (also the default run opts): align (left|center|right|both), after (pt), before (pt),
     * fill (shading), border (hex, left bar), indent (cm), style.
     */
    public function para(string|array $text, array $o = []): self
    {
        $this->body .= self::p($text, $o);
        return $this;
    }

    /** A bulleted (or, with $numbered, numbered — restarting at 1) list of strings or run arrays. */
    public function bullets(array $items, bool $numbered = false, array $o = []): self
    {
        $num = $numbered ? 2 + ++$this->lists : 1; // numId 1 = bullets; 3+ = a numbered list each (own restart)
        foreach ($items as $it) {
            $this->body .= self::p($it, $o + ['after' => 3], '<w:numPr><w:ilvl w:val="0"/><w:numId w:val="' . $num . '"/></w:numPr>');
        }
        return $this;
    }

    /** A shaded call-out box (one paragraph). */
    public function callout(string|array $text, string $fill, string $color = '1D2730', string $bar = ''): self
    {
        return $this->para($text, ['fill' => $fill, 'color' => $color, 'border' => $bar ?: $fill, 'after' => 8, 'indent' => 0.15]);
    }

    public function pageBreak(): self
    {
        $this->body .= '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
        return $this;
    }

    /**
     * Table. $cols: column widths (cm). $rows: first row is the header (repeated on each page); cells are
     * strings or ['text' => ... (or 'runs' => [[text, opts], ...]), 'fill', 'color', 'bold', 'align' (left|center|right), 'font'].
     * Options: size (pt, default 9), headFill, headColor, zebra (hex), align per column, header (bool).
     */
    public function table(array $cols, array $rows, array $o = []): self
    {
        $size = $o['size'] ?? 9;
        $tw = fn(float $cm) => (int)round($cm * 567);
        $b = fn($t) => "<w:$t w:val=\"single\" w:sz=\"4\" w:space=\"0\" w:color=\"D9DEE3\"/>";
        $x = '<w:tbl><w:tblPr><w:tblW w:w="' . $tw(array_sum($cols)) . '" w:type="dxa"/><w:tblLayout w:type="fixed"/>'
            . '<w:tblBorders>' . $b('top') . $b('left') . $b('bottom') . $b('right') . $b('insideH') . $b('insideV') . '</w:tblBorders>'
            . '<w:tblCellMar><w:top w:w="40" w:type="dxa"/><w:left w:w="80" w:type="dxa"/><w:bottom w:w="40" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>';
        foreach ($cols as $c) {
            $x .= '<w:gridCol w:w="' . $tw($c) . '"/>';
        }
        $x .= '</w:tblGrid>';
        foreach (array_values($rows) as $ri => $row) {
            $head = $ri === 0 && ($o['header'] ?? true);
            $x .= '<w:tr><w:trPr><w:cantSplit/>' . ($head ? '<w:tblHeader/>' : '') . '</w:trPr>';
            foreach (array_values($row) as $ci => $cell) {
                $c = is_array($cell) ? $cell : ['text' => (string)$cell];
                $fill = $c['fill'] ?? ($head ? ($o['headFill'] ?? '3A3B3D') : (isset($o['zebra']) && $ri % 2 === 0 ? $o['zebra'] : null));
                $x .= '<w:tc><w:tcPr><w:tcW w:w="' . $tw($cols[$ci] ?? 2) . '" w:type="dxa"/>'
                    . ($fill ? '<w:shd w:val="clear" w:color="auto" w:fill="' . $fill . '"/>' : '') . '<w:vAlign w:val="center"/></w:tcPr>'
                    . self::p($c['runs'] ?? (string)$c['text'], [
                        'size' => $c['size'] ?? $size, 'bold' => $c['bold'] ?? $head, 'after' => 0,
                        'color' => $c['color'] ?? ($head ? ($o['headColor'] ?? 'FFFFFF') : '1D2730'),
                        'align' => $c['align'] ?? ($o['align'][$ci] ?? 'left'), 'font' => $c['font'] ?? null,
                    ]) . '</w:tc>';
            }
            $x .= '</w:tr>';
        }
        $this->body .= $x . '</w:tbl>' . self::p('', ['after' => 4, 'size' => 4]);
        return $this;
    }

    /** Writes the document to a file. */
    public function save(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot write $path");
        }
        $ct = 'application/vnd.openxmlformats-officedocument.wordprocessingml.';
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="' . $ct . 'document.main+xml"/><Override PartName="/word/styles.xml" ContentType="' . $ct . 'styles+xml"/>'
            . '<Override PartName="/word/numbering.xml" ContentType="' . $ct . 'numbering+xml"/><Override PartName="/word/footer1.xml" ContentType="' . $ct . 'footer+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>');
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::esc($this->title) . '</dc:title><dc:creator>' . self::esc($this->author) . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified></cp:coreProperties>');
        $r = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="' . $r . 'styles" Target="styles.xml"/><Relationship Id="rId2" Type="' . $r . 'numbering" Target="numbering.xml"/>'
            . '<Relationship Id="rId3" Type="' . $r . 'footer" Target="footer1.xml"/></Relationships>');
        $zip->addFromString('word/styles.xml', $this->styles());
        $zip->addFromString('word/numbering.xml', $this->numbering());
        $zip->addFromString('word/footer1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr ' . self::NS . '><w:p><w:pPr><w:tabs><w:tab w:val="right" w:pos="9865"/></w:tabs></w:pPr>'
            . self::run($this->footer, ['size' => 8, 'color' => '6B7A85']) . '<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="6B7A85"/></w:rPr><w:tab/><w:t xml:space="preserve">Page </w:t></w:r>'
            . '<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="6B7A85"/></w:rPr><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="6B7A85"/></w:rPr><w:instrText xml:space="preserve"> PAGE </w:instrText></w:r>'
            . '<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="6B7A85"/></w:rPr><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="6B7A85"/></w:rPr><w:t>1</w:t></w:r>'
            . '<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="6B7A85"/></w:rPr><w:fldChar w:fldCharType="end"/></w:r></w:p></w:ftr>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document ' . self::NS . '><w:body>' . $this->body
            . '<w:sectPr><w:footerReference w:type="default" r:id="rId3"/><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1021" w:right="1021" w:bottom="1021" w:left="1021" w:header="567" w:footer="454" w:gutter="0"/></w:sectPr></w:body></w:document>');
        $zip->close();
    }

    /** Sends the document as a download (the caller exits). */
    public function send(string $fileName): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        try {
            $this->save($tmp);
            header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
            header('Content-Disposition: attachment; filename="' . str_replace('"', '', $fileName) . '"');
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    private const NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    private static function p(string|array $text, array $o, string $extraPPr = ''): string
    {
        $ppr = !empty($o['style']) ? '<w:pStyle w:val="' . $o['style'] . '"/>' : '';
        $ppr .= $extraPPr;
        if (!empty($o['border'])) {
            $ppr .= '<w:pBdr><w:left w:val="single" w:sz="24" w:space="6" w:color="' . $o['border'] . '"/></w:pBdr>';
        }
        if (!empty($o['fill'])) {
            $ppr .= '<w:shd w:val="clear" w:color="auto" w:fill="' . $o['fill'] . '"/>';
        }
        $ppr .= '<w:spacing w:before="' . (int)(($o['before'] ?? 0) * 20) . '" w:after="' . (int)(($o['after'] ?? 6) * 20) . '"/>';
        if (!empty($o['indent'])) {
            $ppr .= '<w:ind w:left="' . (int)round($o['indent'] * 567) . '" w:right="' . (int)round($o['indent'] * 567) . '"/>';
        }
        if (!empty($o['align']) && $o['align'] !== 'left') {
            $ppr .= '<w:jc w:val="' . $o['align'] . '"/>';
        }
        $runs = is_array($text) ? $text : [[$text, []]];
        $x = '<w:p><w:pPr>' . $ppr . '</w:pPr>';
        foreach ($runs as [$t, $ro]) {
            $x .= self::run((string)$t, $ro + $o);
        }
        return $x . '</w:p>';
    }

    private static function run(string $t, array $o): string
    {
        $rpr = (!empty($o['font']) ? '<w:rFonts w:ascii="' . $o['font'] . '" w:hAnsi="' . $o['font'] . '"/>' : '')
            . (!empty($o['bold']) ? '<w:b/>' : '') . (!empty($o['italic']) ? '<w:i/>' : '')
            . (!empty($o['color']) ? '<w:color w:val="' . $o['color'] . '"/>' : '')
            . (!empty($o['size']) ? '<w:sz w:val="' . (int)round($o['size'] * 2) . '"/>' : '');
        // A line break ("\n") inside a run becomes <w:br/>.
        $text = implode('<w:br/>', array_map(fn($line) => '<w:t xml:space="preserve">' . self::esc($line) . '</w:t>', explode("\n", $t)));
        return '<w:r>' . ($rpr ? "<w:rPr>$rpr</w:rPr>" : '') . $text . '</w:r>';
    }

    private function styles(): string
    {
        $h = fn($n, $size, $color, $before, $after) => '<w:style w:type="paragraph" w:styleId="Heading' . $n . '"><w:name w:val="heading ' . $n . '"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:keepNext/><w:keepLines/><w:spacing w:before="' . ($before * 20) . '" w:after="' . ($after * 20) . '"/><w:outlineLvl w:val="' . ($n - 1) . '"/></w:pPr>'
            . '<w:rPr><w:b/><w:color w:val="' . $color . '"/><w:sz w:val="' . ($size * 2) . '"/></w:rPr></w:style>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles ' . self::NS . '>'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="' . self::FONT . '" w:hAnsi="' . self::FONT . '" w:cs="' . self::FONT . '"/><w:sz w:val="20"/><w:szCs w:val="20"/><w:color w:val="1D2730"/><w:lang w:val="en-ZA"/></w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="264" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:qFormat/><w:pPr><w:spacing w:after="120"/></w:pPr><w:rPr><w:b/><w:color w:val="3A3B3D"/><w:sz w:val="52"/></w:rPr></w:style>'
            . $h(1, 16, '3A3B3D', 18, 6) . $h(2, 13, 'F58220', 12, 4) . $h(3, 11, '3A3B3D', 10, 3)
            . '<w:style w:type="table" w:default="1" w:styleId="TableNormal"><w:name w:val="Normal Table"/><w:tblPr><w:tblInd w:w="0" w:type="dxa"/><w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="108" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="108" w:type="dxa"/></w:tblCellMar></w:tblPr></w:style>'
            . '</w:styles>';
    }

    private function numbering(): string
    {
        $lvl = fn($fmt, $text) => '<w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="' . $fmt . '"/><w:lvlText w:val="' . $text . '"/><w:lvlJc w:val="left"/><w:pPr><w:ind w:left="360" w:hanging="360"/></w:pPr>'
            . ($fmt === 'bullet' ? '<w:rPr><w:rFonts w:ascii="Symbol" w:hAnsi="Symbol" w:hint="default"/></w:rPr>' : '') . '</w:lvl>';
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:numbering ' . self::NS . '>'
            . '<w:abstractNum w:abstractNumId="0"><w:multiLevelType w:val="singleLevel"/>' . $lvl('bullet', "\u{F0B7}") . '</w:abstractNum>'
            . '<w:abstractNum w:abstractNumId="1"><w:multiLevelType w:val="singleLevel"/>' . $lvl('decimal', '%1.') . '</w:abstractNum>'
            . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num><w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>';
        for ($i = 1; $i <= $this->lists; $i++) {
            $x .= '<w:num w:numId="' . (2 + $i) . '"><w:abstractNumId w:val="1"/><w:lvlOverride w:ilvl="0"><w:startOverride w:val="1"/></w:lvlOverride></w:num>';
        }
        return $x . '</w:numbering>';
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
