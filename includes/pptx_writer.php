<?php
/**
 * Minimal PowerPoint (.pptx) writer — ZipArchive and hand-written Office Open XML, no library.
 *
 * 16:9 slides with text boxes, rectangles (also used as bar-chart bars) and tables. Positions and
 * sizes are in inches; font sizes in points; colours as 6-digit hex without '#'.
 *
 *   $p = new PptxWriter('Title');
 *   $s = $p->slide();
 *   $s->text(0.5, 0.4, 12, 0.8, 'Heading', ['size' => 28, 'bold' => true]);
 *   $s->table(0.5, 1.5, [3, 2], [['A', 'B'], ['1', '2']]);
 *   $p->send('deck.pptx');
 */
class PptxWriter
{
    public const W = 13.333; // slide width, inches
    public const H = 7.5;    // slide height, inches
    public const FONT = 'Calibri';

    /** @var PptxSlide[] */
    private array $slides = [];

    public function __construct(private string $title = 'Presentation', private string $author = '')
    {
    }

    public function slide(): PptxSlide
    {
        return $this->slides[] = new PptxSlide();
    }

    /** Writes the presentation to a file. */
    public function save(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot write $path");
        }
        $n = count($this->slides);
        $zip->addFromString('[Content_Types].xml', $this->contentTypes($n));
        $zip->addFromString('_rels/.rels', self::rels([
            ['officeDocument', 'ppt/presentation.xml'],
            ['http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml'],
            ['extended-properties', 'docProps/app.xml'],
        ]));
        $zip->addFromString('docProps/core.xml', $this->core());
        $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>MEL System</Application><Slides>' . $n . '</Slides></Properties>');
        $zip->addFromString('ppt/presentation.xml', $this->presentation($n));
        $rels = [['slideMaster', 'slideMasters/slideMaster1.xml'], ['theme', 'theme/theme1.xml']];
        for ($i = 1; $i <= $n; $i++) {
            $rels[] = ['slide', "slides/slide$i.xml"];
        }
        $zip->addFromString('ppt/_rels/presentation.xml.rels', self::rels($rels));
        $zip->addFromString('ppt/slideMasters/slideMaster1.xml', $this->master());
        $zip->addFromString('ppt/slideMasters/_rels/slideMaster1.xml.rels', self::rels([['slideLayout', '../slideLayouts/slideLayout1.xml'], ['theme', '../theme/theme1.xml']]));
        $zip->addFromString('ppt/slideLayouts/slideLayout1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:sldLayout ' . self::NS . ' type="blank" preserve="1"><p:cSld name="Blank">' . self::emptyTree() . '</p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>');
        $zip->addFromString('ppt/slideLayouts/_rels/slideLayout1.xml.rels', self::rels([['slideMaster', '../slideMasters/slideMaster1.xml']]));
        $zip->addFromString('ppt/theme/theme1.xml', $this->theme());
        foreach ($this->slides as $i => $s) {
            $zip->addFromString('ppt/slides/slide' . ($i + 1) . '.xml', $s->xml());
            $zip->addFromString('ppt/slides/_rels/slide' . ($i + 1) . '.xml.rels', self::rels([['slideLayout', '../slideLayouts/slideLayout1.xml']]));
        }
        $zip->close();
    }

    /** Sends the presentation as a download and ends nothing (the caller exits). */
    public function send(string $fileName): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pptx');
        try {
            $this->save($tmp);
            header('Content-Type: application/vnd.openxmlformats-officedocument.presentationml.presentation');
            header('Content-Disposition: attachment; filename="' . str_replace('"', '', $fileName) . '"');
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    public const NS = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';

    public static function emptyTree(): string
    {
        return '<p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr></p:spTree>';
    }

    /** A .rels part: [[type (short name or full URI), target], ...]. */
    private static function rels(array $rels): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($rels as $i => [$type, $target]) {
            $uri = str_contains($type, '://') ? $type : 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/' . $type;
            $x .= '<Relationship Id="rId' . ($i + 1) . '" Type="' . $uri . '" Target="' . $target . '"/>';
        }
        return $x . '</Relationships>';
    }

    private function contentTypes(int $n): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>'
            . '<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml"/>'
            . '<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideLayout+xml"/>'
            . '<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
        for ($i = 1; $i <= $n; $i++) {
            $x .= '<Override PartName="/ppt/slides/slide' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/>';
        }
        return $x . '</Types>';
    }

    private function core(): string
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::esc($this->title) . '</dc:title><dc:creator>' . self::esc($this->author) . '</dc:creator>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified></cp:coreProperties>';
    }

    private function presentation(int $n): string
    {
        $ids = '';
        for ($i = 0; $i < $n; $i++) {
            $ids .= '<p:sldId id="' . (256 + $i) . '" r:id="rId' . ($i + 3) . '"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:presentation ' . self::NS . ' saveSubsetFonts="1">'
            . '<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst><p:sldIdLst>' . $ids . '</p:sldIdLst>'
            . '<p:sldSz cx="' . self::emu(self::W) . '" cy="' . self::emu(self::H) . '"/><p:notesSz cx="6858000" cy="9144000"/></p:presentation>';
    }

    private function master(): string
    {
        $lvl = '<a:lvl1pPr><a:defRPr sz="1800"><a:solidFill><a:schemeClr val="tx1"/></a:solidFill><a:latin typeface="+mn-lt"/></a:defRPr></a:lvl1pPr>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:sldMaster ' . self::NS . '><p:cSld><p:bg><p:bgRef idx="1001"><a:schemeClr val="bg1"/></p:bgRef></p:bg>' . self::emptyTree() . '</p:cSld>'
            . '<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
            . '<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/></p:sldLayoutIdLst>'
            . "<p:txStyles><p:titleStyle>$lvl</p:titleStyle><p:bodyStyle>$lvl</p:bodyStyle><p:otherStyle>$lvl</p:otherStyle></p:txStyles></p:sldMaster>";
    }

    private function theme(): string
    {
        $c = fn($name, $hex) => "<a:$name><a:srgbClr val=\"$hex\"/></a:$name>";
        $fill = '<a:solidFill><a:schemeClr val="phClr"/></a:solidFill>';
        $ln = '<a:ln w="9525"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="MEL"><a:themeElements>'
            . '<a:clrScheme name="MEL"><a:dk1><a:srgbClr val="1D2730"/></a:dk1><a:lt1><a:srgbClr val="FFFFFF"/></a:lt1>' . $c('dk2', '3A3B3D') . $c('lt2', 'F4F6F8')
            . $c('accent1', 'F58220') . $c('accent2', '3A3B3D') . $c('accent3', '0A7D55') . $c('accent4', 'B3261E') . $c('accent5', '2F6FED') . $c('accent6', 'A86400')
            . $c('hlink', '2F6FED') . $c('folHlink', '6B7A85') . '</a:clrScheme>'
            . '<a:fontScheme name="MEL"><a:majorFont><a:latin typeface="' . self::FONT . '"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont><a:minorFont><a:latin typeface="' . self::FONT . '"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont></a:fontScheme>'
            . '<a:fmtScheme name="MEL"><a:fillStyleLst>' . str_repeat($fill, 3) . '</a:fillStyleLst><a:lnStyleLst>' . str_repeat($ln, 3) . '</a:lnStyleLst>'
            . '<a:effectStyleLst>' . str_repeat('<a:effectStyle><a:effectLst/></a:effectStyle>', 3) . '</a:effectStyleLst><a:bgFillStyleLst>' . str_repeat($fill, 3) . '</a:bgFillStyleLst></a:fmtScheme>'
            . '</a:themeElements><a:objectDefaults/><a:extraClrSchemeLst/></a:theme>';
    }

    public static function emu(float $inches): int
    {
        return (int)round($inches * 914400);
    }

    public static function esc(string $s): string
    {
        // Strip characters XML 1.0 does not allow.
        return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

class PptxSlide
{
    private array $shapes = [];
    private int $id = 2;
    private ?string $bg = null;

    /** Solid slide background. */
    public function background(string $hex): self
    {
        $this->bg = $hex;
        return $this;
    }

    /**
     * Text box. $text: a string (lines split on "\n" become paragraphs) or a list of paragraphs,
     * each a string or ['text' => ..., + any option below for that paragraph], or a list of runs ['runs' => [[text, opts], ...]].
     * Options: size (pt), bold, italic, color, align (l|ctr|r), fill, line, valign (t|ctr|b), bullet (true / '1.' numbering),
     * inset (in), spaceAfter (pt), font.
     */
    public function text(float $x, float $y, float $w, float $h, string|array $text, array $o = []): self
    {
        $paras = is_array($text) ? $text : explode("\n", $text);
        $ins = PptxWriter::emu($o['inset'] ?? 0.08);
        $body = '<p:txBody><a:bodyPr wrap="square" lIns="' . $ins . '" tIns="' . $ins . '" rIns="' . $ins . '" bIns="' . $ins . '" anchor="' . ($o['valign'] ?? 't') . '"><a:noAutofit/></a:bodyPr><a:lstStyle/>';
        foreach ($paras as $p) {
            $po = is_array($p) ? $p + $o : ['text' => $p] + $o;
            $body .= self::para($po);
        }
        $body .= '</p:txBody>';
        $this->shapes[] = $this->sp($x, $y, $w, $h, $o['fill'] ?? null, $o['line'] ?? null, $o['geom'] ?? 'rect', $body, true);
        return $this;
    }

    /** Filled rectangle (bars, tiles, rules). */
    public function rect(float $x, float $y, float $w, float $h, string $fill, ?string $line = null, string $geom = 'rect'): self
    {
        $this->shapes[] = $this->sp($x, $y, $w, $h, $fill, $line, $geom, '', false);
        return $this;
    }

    /**
     * Table. $cols: column widths (in). $rows: first row is the header; cells are strings or
     * ['text' => ..., 'fill' => hex, 'color' => hex, 'bold' => bool, 'align' => l|ctr|r].
     * Options: size (pt, default 10), headFill, headColor, rowH (in), zebra (hex), align per column (['l','r',...]).
     */
    public function table(float $x, float $y, array $cols, array $rows, array $o = []): self
    {
        $size = (int)round(($o['size'] ?? 10) * 100);
        $rowH = PptxWriter::emu($o['rowH'] ?? 0.3);
        $grid = '';
        foreach ($cols as $cw) {
            $grid .= '<a:gridCol w="' . PptxWriter::emu($cw) . '"/>';
        }
        $border = fn($tag) => "<a:$tag w=\"6350\"><a:solidFill><a:srgbClr val=\"D9DEE3\"/></a:solidFill></a:$tag>";
        $trs = '';
        foreach (array_values($rows) as $ri => $row) {
            $head = $ri === 0 && ($o['header'] ?? true);
            $trs .= '<a:tr h="' . $rowH . '">';
            foreach (array_values($row) as $ci => $cell) {
                $c = is_array($cell) ? $cell : ['text' => (string)$cell];
                $fill = $c['fill'] ?? ($head ? ($o['headFill'] ?? '3A3B3D') : (isset($o['zebra']) && $ri % 2 === 0 ? $o['zebra'] : null));
                $p = self::para([
                    'text' => (string)$c['text'], 'size' => $c['size'] ?? ($size / 100), 'bold' => $c['bold'] ?? $head,
                    'color' => $c['color'] ?? ($head ? ($o['headColor'] ?? 'FFFFFF') : '1D2730'), 'align' => $c['align'] ?? ($o['align'][$ci] ?? 'l'), 'font' => $c['font'] ?? null,
                ]);
                $trs .= '<a:tc><a:txBody><a:bodyPr/><a:lstStyle/>' . $p . '</a:txBody><a:tcPr marL="54864" marR="54864" marT="27432" marB="27432" anchor="ctr">'
                    . $border('lnL') . $border('lnR') . $border('lnT') . $border('lnB')
                    . ($fill ? '<a:solidFill><a:srgbClr val="' . $fill . '"/></a:solidFill>' : '<a:noFill/>') . '</a:tcPr></a:tc>';
            }
            $trs .= '</a:tr>';
        }
        $id = $this->id++;
        $w = array_sum($cols);
        $this->shapes[] = '<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="' . $id . '" name="Table ' . $id . '"/><p:cNvGraphicFramePr><a:graphicFrameLocks noGrp="1"/></p:cNvGraphicFramePr><p:nvPr/></p:nvGraphicFramePr>'
            . '<p:xfrm><a:off x="' . PptxWriter::emu($x) . '" y="' . PptxWriter::emu($y) . '"/><a:ext cx="' . PptxWriter::emu($w) . '" cy="' . ($rowH * count($rows)) . '"/></p:xfrm>'
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table"><a:tbl><a:tblPr firstRow="1" bandRow="1"/><a:tblGrid>' . $grid . '</a:tblGrid>' . $trs
            . '</a:tbl></a:graphicData></a:graphic></p:graphicFrame>';
        return $this;
    }

    public function xml(): string
    {
        $bg = $this->bg ? '<p:bg><p:bgPr><a:solidFill><a:srgbClr val="' . $this->bg . '"/></a:solidFill><a:effectLst/></p:bgPr></p:bg>' : '';
        $tree = substr(PptxWriter::emptyTree(), 0, -strlen('</p:spTree>')) . implode('', $this->shapes) . '</p:spTree>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:sld ' . PptxWriter::NS . '><p:cSld>' . $bg . $tree . '</p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sld>';
    }

    private function sp(float $x, float $y, float $w, float $h, ?string $fill, ?string $line, string $geom, string $body, bool $isText): string
    {
        $id = $this->id++;
        return '<p:sp><p:nvSpPr><p:cNvPr id="' . $id . '" name="Shape ' . $id . '"/><p:cNvSpPr' . ($isText ? ' txBox="1"' : '') . '/><p:nvPr/></p:nvSpPr>'
            . '<p:spPr><a:xfrm><a:off x="' . PptxWriter::emu($x) . '" y="' . PptxWriter::emu($y) . '"/><a:ext cx="' . PptxWriter::emu(max(0.01, $w)) . '" cy="' . PptxWriter::emu(max(0.01, $h)) . '"/></a:xfrm>'
            . '<a:prstGeom prst="' . $geom . '"><a:avLst/></a:prstGeom>'
            . ($fill ? '<a:solidFill><a:srgbClr val="' . $fill . '"/></a:solidFill>' : '<a:noFill/>')
            . ($line ? '<a:ln w="9525"><a:solidFill><a:srgbClr val="' . $line . '"/></a:solidFill></a:ln>' : '<a:ln><a:noFill/></a:ln>')
            . '</p:spPr>' . ($body ?: '<p:txBody><a:bodyPr/><a:lstStyle/><a:p><a:endParaRPr lang="en-ZA"/></a:p></p:txBody>') . '</p:sp>';
    }

    /** One paragraph: ['text' or 'runs', size, bold, italic, color, align, bullet, spaceAfter, font]. */
    private static function para(array $o): string
    {
        $size = (int)round(($o['size'] ?? 14) * 100);
        $ppr = '<a:pPr algn="' . ($o['align'] ?? 'l') . '"';
        $bullet = $o['bullet'] ?? false;
        $ppr .= $bullet ? ' marL="228600" indent="-228600">' : '>';
        if (!empty($o['spaceAfter'])) {
            $ppr .= '<a:spcAft><a:spcPts val="' . (int)($o['spaceAfter'] * 100) . '"/></a:spcAft>';
        }
        if ($bullet === true) {
            $ppr .= '<a:buFont typeface="Arial"/><a:buChar char="&#8226;"/>';
        } elseif (is_string($bullet)) {
            $ppr .= '<a:buFont typeface="+mj-lt"/><a:buAutoNum type="arabicPeriod"/>';
        } else {
            $ppr .= '<a:buNone/>';
        }
        $ppr .= '</a:pPr>';
        $runs = $o['runs'] ?? [[(string)($o['text'] ?? ''), []]];
        $x = '<a:p>' . $ppr;
        foreach ($runs as [$t, $ro]) {
            $ro += $o;
            $x .= '<a:r><a:rPr lang="en-ZA" sz="' . (int)round(($ro['size'] ?? 14) * 100) . '" b="' . (!empty($ro['bold']) ? 1 : 0) . '" i="' . (!empty($ro['italic']) ? 1 : 0) . '" dirty="0">'
                . '<a:solidFill><a:srgbClr val="' . ($ro['color'] ?? '1D2730') . '"/></a:solidFill><a:latin typeface="' . ($ro['font'] ?? PptxWriter::FONT) . '"/></a:rPr>'
                . '<a:t>' . PptxWriter::esc((string)$t) . '</a:t></a:r>';
        }
        return $x . '<a:endParaRPr lang="en-ZA" sz="' . $size . '"/></a:p>';
    }
}
