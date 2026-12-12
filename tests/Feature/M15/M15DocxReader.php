<?php

namespace Tests\Feature\M15;

use RuntimeException;
use ZipArchive;

/**
 * M15.1 read-only DOCX reader for verifying the frozen M11 v1.4.3 appendices.
 * Does not modify the source document in any way.
 */
class M15DocxReader
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** @var array<int, array{kind:string, text:string, rows?:array<int, array<int, string>>}> */
    private array $blocks;

    public function __construct(private readonly string $path)
    {
        if (!is_file($path)) throw new RuntimeException("DOCX not found: {$path}");

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new RuntimeException("Cannot open DOCX: {$path}");
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if (!is_string($xml) || $xml === '') throw new RuntimeException("word/document.xml missing in {$path}");

        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = false;
        if (@$dom->loadXML($xml) === false) throw new RuntimeException("Cannot parse word/document.xml in {$path}");

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', self::W);

        $body = $xpath->query('/w:document/w:body');
        $bodyNode = $body && $body->length ? $body->item(0) : null;
        if (!$bodyNode) throw new RuntimeException("No document body in {$path}");

        $this->blocks = [];
        foreach ($bodyNode->childNodes as $child) {
            if (!$child instanceof \DOMElement) continue;
            if ($child->localName === 'p') {
                $text = self::nodeText($xpath, $child);
                if (trim($text) !== '') $this->blocks[] = ['kind' => 'p', 'text' => trim($text)];
            } elseif ($child->localName === 'tbl') {
                $rows = [];
                $trList = $xpath->query('w:tr', $child);
                if ($trList) {
                    foreach ($trList as $tr) {
                        if (!$tr instanceof \DOMElement) continue;
                        $cells = [];
                        $tcList = $xpath->query('w:tc', $tr);
                        if ($tcList) {
                            foreach ($tcList as $tc) {
                                if (!$tc instanceof \DOMElement) continue;
                                $cells[] = self::nodeText($xpath, $tc);
                            }
                        }
                        $rows[] = $cells;
                    }
                }
                $text = '';
                foreach ($rows as $row) $text .= ' | ' . implode(' | ', $row);
                $this->blocks[] = ['kind' => 'tbl', 'text' => trim($text, " |\n\r\t"), 'rows' => $rows];
            }
        }
    }

    public static function nodeText(\DOMXPath $xpath, \DOMNode $node): string
    {
        $parts = [];
        $tList = $xpath->query('.//w:t', $node);
        if ($tList) foreach ($tList as $t) $parts[] = $t->textContent;
        return implode('', $parts);
    }

    /** @return array<int, array{kind:string, text:string, rows?:array<int, array<int, string>>}> */
    public function blocks(): array { return $this->blocks; }

    /** @return array<int, array<int, array<int, string>>> */
    public function tables(): array
    {
        $tables = [];
        foreach ($this->blocks as $block) if ($block['kind'] === 'tbl') $tables[] = $block['rows'] ?? [];
        return $tables;
    }

    public function renderedText(): string
    {
        $out = '';
        foreach ($this->blocks as $block) $out .= "\n" . $block['text'];
        return $out;
    }

    /**
     * @param array<int, string> $requiredHeader
     * @return array<int, array<int, string>>|null
     */
    public function findTable(array $requiredHeader): ?array
    {
        foreach ($this->tables() as $table) {
            if ($table === []) continue;
            $header = array_map(fn ($c) => trim($c), $table[0]);
            $ok = true;
            foreach ($requiredHeader as $needle) if (!in_array($needle, $header, true)) { $ok = false; break; }
            if ($ok) return $table;
        }
        return null;
    }

    public function findTableBySize(int $rowCount): ?array
    {
        foreach ($this->tables() as $table) if (count($table) === $rowCount) return $table;
        return null;
    }

    /** Extract raw rendered text of a section from one heading prefix to the next heading prefix. */
    public function section(string $startPrefix, string $endPrefix): string
    {
        $out = '';
        $in = false;
        foreach ($this->blocks as $block) {
            if ($block['kind'] === 'p') {
                if (str_starts_with($block['text'], $startPrefix)) { $in = true; }
                elseif ($in && str_starts_with($block['text'], $endPrefix)) break;
            }
            if ($in) $out .= "\n" . $block['text'];
        }
        return $out;
    }

    /**
     * Locate the frozen M11 v1.4.3 Word document without assuming a particular
     * checkout directory. Resolution order:
     *   1. M11_V1_4_3_DOCX (absolute path to the file)
     *   2. M11_DELIVERY_DIR (directory containing the delivery package)
     *   3. <app>/docs
     *   4. M11_Delivery_v1.4.3 in the app, its parent, or its grandparent
     *   5. <app>/storage/app/M11_Delivery_v1.4.3
     */
    public static function m11V143Path(): ?string
    {
        $name = 'M11_ISO_Catalog_Matrix_v1.4.3_Complete.docx';
        $env = getenv('M11_V1_4_3_DOCX');
        if (is_string($env) && $env !== '' && is_file($env)) return $env;

        $root = base_path();
        $candidates = [];

        $delivery = getenv('M11_DELIVERY_DIR');
        if (is_string($delivery) && $delivery !== '') {
            $candidates[] = rtrim($delivery, '/\\') . DIRECTORY_SEPARATOR . $name;
        }

        $candidates[] = $root . '/docs/' . $name;
        $candidates[] = $root . '/M11_Delivery_v1.4.3/' . $name;
        $candidates[] = dirname($root, 1) . '/M11_Delivery_v1.4.3/' . $name;
        $candidates[] = dirname($root, 2) . '/M11_Delivery_v1.4.3/' . $name;
        $candidates[] = storage_path('app/M11_Delivery_v1.4.3/' . $name);

        foreach ($candidates as $candidate) if (is_file($candidate)) return $candidate;
        return null;
    }

    public static function m11V143(): self
    {
        $path = self::m11V143Path();
        if ($path === null) {
            throw new RuntimeException(
                'M11_ISO_Catalog_Matrix_v1.4.3_Complete.docx not found; checked repo docs, M11_Delivery_v1.4.3 checkout, and M11_V1_4_3_DOCX.'
            );
        }
        return new self($path);
    }
}
