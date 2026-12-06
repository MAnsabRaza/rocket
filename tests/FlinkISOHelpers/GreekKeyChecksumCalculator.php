<?php
namespace Tests\FlinkISOHelpers;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Stable checksum helper for the pre-M12 Greek translation catalogue. */
class GreekKeyChecksumCalculator
{
    public static function snapshot(?string $root = null): array
    {
        $root = $root ?: base_path('lang/el'); $entries = [];
        if (!is_dir($root)) return ['count'=>0,'checksum'=>hash('sha256',''),'entries'=>[]];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') continue;
            $tree = require $file->getPathname(); if (!is_array($tree)) continue;
            $relative = str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
            self::flatten($tree, pathinfo($relative, PATHINFO_FILENAME), $entries);
        }
        ksort($entries, SORT_STRING);
        return ['count'=>count($entries),'checksum'=>hash('sha256',json_encode($entries,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),'entries'=>$entries];
    }

    private static function flatten(array $node, string $prefix, array &$out): void
    {
        foreach ($node as $key=>$value) {
            $path=$prefix.'.'.$key;
            if (is_array($value)) self::flatten($value,$path,$out);
            elseif (is_string($value) && $value !== '') $out[$path]=$value;
        }
    }
}
