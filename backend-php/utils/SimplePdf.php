<?php
// Minimal dependency-free PDF writer (no Composer/library available on this host).
// Supports: text (Helvetica core font, no embedding needed), filled rects, lines,
// and one embedded raster image (logo) via DCTDecode (JPEG) — PDF has native JPEG
// support, so GD's imagejpeg() output can be embedded as-is without extra encoding.

class SimplePdf {
    private $pageWidth = 595.28;  // A4 in points
    private $pageHeight = 841.89;
    private $pages = [''];   // one content stream per page; drawing always targets the last one
    private $image = null; // ['data' => jpeg bytes, 'width' => px, 'height' => px] -- page 1 only

    // Starts a new page. Callers own their own $y (SimplePdf has no layout state beyond the
    // content streams), so after calling this, reset $y back to your top margin and re-draw
    // any per-page furniture (header bar, repeated table header) yourself.
    public function newPage() {
        $this->pages[] = '';
    }

    private function appendContent($str) {
        $last = count($this->pages) - 1;
        $this->pages[$last] .= $str;
    }

    public function setFillColor($r, $g, $b) {
        $this->appendContent(sprintf("%.3F %.3F %.3F rg\n", $r / 255, $g / 255, $b / 255));
    }

    public function setTextColor($r, $g, $b) {
        $this->appendContent(sprintf("%.3F %.3F %.3F rg\n", $r / 255, $g / 255, $b / 255));
    }

    // x, y measured from the TOP-LEFT of the page (like CSS), converted to PDF's
    // bottom-left origin internally so callers don't have to think about it.
    public function rect($x, $y, $w, $h) {
        $pdfY = $this->pageHeight - $y - $h;
        $this->appendContent(sprintf("%.2F %.2F %.2F %.2F re f\n", $x, $pdfY, $w, $h));
    }

    public function line($x1, $y1, $x2, $y2, $width = 1) {
        $py1 = $this->pageHeight - $y1;
        $py2 = $this->pageHeight - $y2;
        $this->appendContent(sprintf("%.2F w\n%.2F %.2F m %.2F %.2F l S\n", $width, $x1, $py1, $x2, $py2));
    }

    public function text($x, $y, $text, $size = 10, $bold = false) {
        $font = $bold ? 'F2' : 'F1';
        $escaped = $this->escape((string)$text);
        $py = $this->pageHeight - $y;
        $this->appendContent(sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $font, $size, $x, $py, $escaped));
    }

    // Embeds a PNG logo by converting it to JPEG in-memory via GD (flattened onto
    // white, since JPEG has no alpha channel), then placing it as an image XObject.
    public function setLogo($pngPath, $x, $y, $displayWidth) {
        if (!function_exists('imagecreatefrompng') || !file_exists($pngPath)) {
            return false;
        }
        $src = @imagecreatefrompng($pngPath);
        if (!$src) return false;

        $w = imagesx($src);
        $h = imagesy($src);
        $bg = imagecreatetruecolor($w, $h);
        imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
        imagecopy($bg, $src, 0, 0, 0, 0, $w, $h);

        ob_start();
        imagejpeg($bg, null, 88);
        $jpegData = ob_get_clean();
        imagedestroy($src);
        imagedestroy($bg);

        $displayHeight = $displayWidth * ($h / $w);
        $this->image = ['data' => $jpegData, 'width' => $w, 'height' => $h];

        $pdfY = $this->pageHeight - $y - $displayHeight;
        $this->appendContent(sprintf("q\n%.2F 0 0 %.2F %.2F %.2F cm\n/Im1 Do\nQ\n", $displayWidth, $displayHeight, $x, $pdfY));
        return true;
    }

    // Base Helvetica with no /Encoding declared falls back to the PDF viewer's default
    // (StandardEncoding) -- writing raw UTF-8 bytes for anything outside plain ASCII (em
    // dashes, curly quotes, accented characters) renders as mojibake ("â€"" etc). Transliterate
    // to the closest ASCII first so every string is safe to embed as a PDF literal.
    private function toAscii($text) {
        // Convert non-breaking spaces (\xC2\xA0 / \u{00A0} / &nbsp;) and unicode space variants
        // to standard ASCII spaces (' ') so iconv doesn't strip them when rendering numbers/text like "1 234 456".
        $text = str_replace(["\xC2\xA0", "\u{00A0}", '&nbsp;'], ' ', (string)$text);
        if (preg_match('/[\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]/u', $text)) {
            $text = preg_replace('/[\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]/u', ' ', $text);
        }
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if ($converted !== false) return $converted;
        }
        return preg_replace('/[\x80-\xFF]/', '?', $text);
    }

    private function escape($text) {
        $text = $this->toAscii($text);
        // PDF literal strings need these three characters backslash-escaped
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    public function output() {
        // Deterministic object numbering so Resources/Kids can reference forward objects
        // before they're written: #1 Catalog, #2 Pages, then a (Page, Contents) pair per
        // page, then the two fonts, then the image (if any) -- matches the original
        // single-page scheme exactly when there's only one page (3,4,5,6,7).
        $pageCount = count($this->pages);
        $fontF1Num = 3 + $pageCount * 2;
        $fontF2Num = $fontF1Num + 1;
        $imageNum = $fontF2Num + 1;

        $resources = "/Font << /F1 $fontF1Num 0 R /F2 $fontF2Num 0 R >>";
        if ($this->image) {
            $resources .= " /XObject << /Im1 $imageNum 0 R >>";
        }

        $kids = [];
        for ($p = 0; $p < $pageCount; $p++) {
            $kids[] = (3 + $p * 2) . ' 0 R';
        }

        $objects = [];
        $objects[] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objects[] = "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count $pageCount >>";

        foreach ($this->pages as $stream) {
            $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {$this->pageWidth} {$this->pageHeight}] "
                . "/Resources << $resources >> /Contents " . (count($objects) + 2) . " 0 R >>";
            $objects[] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        }

        $objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
        $objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>";

        if ($this->image) {
            $imgData = $this->image['data'];
            $objects[] = "<< /Type /XObject /Subtype /Image /Width {$this->image['width']} /Height {$this->image['height']} "
                . "/ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($imgData)
                . " >>\nstream\n" . $imgData . "\nendstream";
        }

        // Assemble with byte-accurate xref offsets
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $num = $i + 1;
            $offsets[$num] = strlen($pdf);
            $pdf .= "$num 0 obj\n$body\nendobj\n";
        }

        $xrefStart = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 $count\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xrefStart\n%%EOF";

        return $pdf;
    }
}
?>
