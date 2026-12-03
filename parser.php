<?php
// parser.php
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

function decode_pdf_string($str) {
    $str = preg_replace_callback('/\\\\([0-7]{1,3})/', function($m) {
        return chr(octdec($m[1]));
    }, $str);
    $str = str_replace(
        ['\\\\', '\\(', '\\)', '\\n', '\\r', '\\t', '\\b', '\\f'],
        ['\\', '(', ')', "\n", "\r", "\t", "\x08", "\x0C"],
        $str
    );
    return $str;
}

function extract_raw_pdf_text($filepath) {
    $content = @file_get_contents($filepath);
    if (!$content) return '';

    $extracted = '';

    // 1. Scan for compressed or uncompressed PDF streams
    if (preg_match_all('/stream[\r\n]+([\s\S]*?)[\r\n]+endstream/m', $content, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[1] as $match) {
            $stream = $match[0];
            $offset = $match[1];

            // Skip streams that are not page text content: embedded photos
            // (/Subtype /Image, or a /DCTDecode-family filter) and embedded
            // font program binaries (FontFile/FontFile2/FontFile3, always
            // marked with /Length1) and XMP /Metadata. This raw scanner has
            // no real notion of PDF object types, so without this check it
            // happily "finds" Tj/TJ-shaped byte patterns inside a resume's
            // headshot photo or its embedded font's glyph table, bloating
            // the extracted text with tens of thousands of characters of
            // binary noise (seen first-hand: one resume's embedded font
            // data alone inflated its "text" from ~4,500 to ~76,000 chars,
            // ~20k AI tokens for a two-page resume).
            $preceding = substr($content, max(0, $offset - 1500), min($offset, 1500));
            if (preg_match('/\/Subtype\s*\/Image/', $preceding)
                || preg_match('/\/Filter\s*\/(DCTDecode|JPXDecode|CCITTFaxDecode|JBIG2Decode)/', $preceding)
                || preg_match('/\/Length1\s+\d/', $preceding)
                || preg_match('/\/Type\s*\/Metadata/', $preceding)) {
                continue;
            }

            $uncompressed = @gzuncompress($stream);
            if ($uncompressed === false) $uncompressed = @gzinflate($stream);
            if ($uncompressed === false) $uncompressed = @zlib_decode($stream);
            if ($uncompressed === false) $uncompressed = $stream;

            // Look for PDF text show commands: (...) Tj, (...) ', (...) ", [(...)] TJ
            // The inner (...) capture allows backslash-escaped characters
            // (\\(, \\), \\\\, etc.) so an escaped paren inside the string,
            // e.g. "(Hons\\)", doesn't get mistaken for the string's closing
            // delimiter and truncate/split the text mid-word.
            if (preg_match_all('/(?:\(((?:\\\\.|[^()])*)\)\s*(?:Tj|\'|\")|\[([\s\S]*?)\]\s*TJ)/s', $uncompressed, $text_matches, PREG_SET_ORDER)) {
                foreach ($text_matches as $tm) {
                    if (isset($tm[1]) && $tm[1] !== '') {
                        $extracted .= decode_pdf_string($tm[1]) . ' ';
                    } elseif (!empty($tm[2])) {
                        if (preg_match_all('/\(((?:\\\\.|[^()])*)\)/s', $tm[2], $parts)) {
                            foreach ($parts[1] as $p) {
                                $extracted .= decode_pdf_string($p);
                            }
                            $extracted .= ' ';
                        }
                    }
                }
            }
        }
    }

    $extracted = trim(preg_replace('/\s+/', ' ', $extracted));
    if (strlen($extracted) > 40) {
        return $extracted;
    }

    // 2. Fallback: printable ASCII sequence extraction
    $plain = preg_replace('/[^\x20-\x7E\x0A\x0D]/', ' ', $content);
    $plain = preg_replace('/\s+/', ' ', $plain);
    return trim($plain);
}

// Some PDFs encode characters outside the Basic Multilingual Plane (emoji
// bullets like the diamond "\u{1F539}" some resumes use instead of "-"/"*")
// as a UTF-16 surrogate pair. Smalot\PdfParser and our own raw-stream
// fallback occasionally mis-decode that pair, producing two standalone
// "lone surrogate" codepoints re-encoded as invalid UTF-8 (CESU-8) --
// MySQL's strict utf8mb4 columns reject those bytes outright (error 1366),
// aborting the whole insert for that one resume. Strip them (and anything
// else that isn't valid UTF-8) rather than let a single bullet character
// take down an entire candidate's screening.
function sanitize_utf8_text($text) {
    if ($text === null || $text === '') return $text;
    // Strip NUL and other C0 control bytes (never legitimate in resume
    // text) as a safety net against any other binary-data-leaking-into-text
    // case our stream-type filtering in extract_raw_pdf_text() doesn't catch.
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);
    $text = preg_replace('/\xED[\xA0-\xBF][\x80-\xBF]/', '', $text);
    if ($text !== '' && !mb_check_encoding($text, 'UTF-8')) {
        $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
        $text = ($clean !== false) ? $clean : preg_replace('/[\x80-\xFF]/', '', $text);
    }
    return $text;
}

// A genuine resume's extracted text is normally a few thousand characters,
// even for a dense 2-pager. This cap is a last-resort backstop against any
// extraction bug -- known (the embedded-font bloat we already fixed) or
// not yet discovered -- that causes runaway text, so a single malformed
// upload can never balloon into a multi-million-character AI prompt.
const MAX_RESUME_TEXT_CHARS = 20000;

function cap_resume_text($text) {
    if ($text === null || $text === '') return $text;
    if (strlen($text) <= MAX_RESUME_TEXT_CHARS) return $text;
    return substr($text, 0, MAX_RESUME_TEXT_CHARS);
}

function extract_text_from_pdf($filepath) {
    if (!file_exists($filepath)) {
        return "";
    }

    $prev_memory_limit = @ini_get('memory_limit');
    @ini_set('memory_limit', '256M');
    $prev_time_limit = @ini_get('max_execution_time');
    @set_time_limit(60);

    $text = '';

    if (class_exists('\Smalot\PdfParser\Parser')) {
        try {
            $parser = new \Smalot\PdfParser\Parser();
            $pdf = $parser->parseFile($filepath);
            $parsed_text = $pdf->getText();
            if ($parsed_text !== null && trim($parsed_text) !== '') {
                $text = $parsed_text;
            }
        } catch (\Throwable $e) {
            error_log("PDF Parse Error ({$filepath}): " . $e->getMessage());
        }
    }

    if (empty(trim($text))) {
        // Fallback to internal raw stream parser
        $raw_extracted = extract_raw_pdf_text($filepath);
        if (!empty(trim($raw_extracted))) {
            $text = $raw_extracted;
        }
    }

    if ($prev_memory_limit !== false) @ini_set('memory_limit', $prev_memory_limit);
    if ($prev_time_limit !== false) @set_time_limit((int)$prev_time_limit);

    $text = cap_resume_text(sanitize_utf8_text($text));

    return ($text !== null && trim($text) !== '') ? $text : "Candidate PDF Resume Uploaded.";
}

function extract_text_from_docx($filepath) {
    if (!file_exists($filepath)) {
        return "";
    }
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($filepath) === true) {
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            if ($xml) {
                $xml = preg_replace('/<\/w:p>/', "\n", $xml);
                $xml = preg_replace('/<\/w:tr>/', "\n", $xml);
                $text = cap_resume_text(sanitize_utf8_text(trim(strip_tags($xml))));
                if (!empty($text)) {
                    return $text;
                }
            }
        }
    }
    return "";
}

function extract_text_from_resume_file($filepath) {
    if (!file_exists($filepath)) return "";
    $ext = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
    if ($ext === 'pdf') {
        return extract_text_from_pdf($filepath);
    } elseif ($ext === 'docx') {
        return extract_text_from_docx($filepath);
    } elseif ($ext === 'txt') {
        return cap_resume_text(sanitize_utf8_text(@file_get_contents($filepath) ?: ""));
    }
    $txt = extract_text_from_pdf($filepath);
    if (!empty(trim($txt)) && $txt !== 'Candidate PDF Resume Uploaded.') {
        return $txt;
    }
    return extract_text_from_docx($filepath);
}

function strip_pii($text) {
    // Basic PII stripping based on regex, replicating strip_pii.py logic
    
    // 1. Remove Emails
    $text = preg_replace('/[a-zA-Z0-9_.+-]+@[a-zA-Z0-9-]+\.[a-zA-Z0-9-.]+/', '[REDACTED EMAIL]', $text);
    
    // 2. Remove Phone Numbers (Malaysia/General)
    // Matches patterns like +6012-3456789, 012-345 6789, etc.
    $text = preg_replace('/(\+?6?01[0-9]{1}-?[0-9]{7,8})|(\+?6?0[1-9]-?[0-9]{7,8})/', '[REDACTED PHONE]', $text);
    
    // 3. Remove IC numbers / Passports (General)
    $text = preg_replace('/[0-9]{6}-[0-9]{2}-[0-9]{4}/', '[REDACTED IC]', $text);
    
    // 4. Remove Name-like structures (Basic sanitization without NLP)
    // In pure PHP, we apply basic regex stripping for privacy.
    
    return $text;
}
?>
