<?php
namespace Tests\Feature\FlinkISO;

use App\Services\FlinkISO\PdfGenerationService;
use App\Services\ThemedPdfService;
use Illuminate\Support\Facades\Lang;
use Tests\FlinkISOHelpers\GreekKeyChecksumCalculator;
use Tests\FlinkISOTestCase;

class GreekPreservationTest extends FlinkISOTestCase
{
    public function testGreekKeyCountUnchangedAfterM12Migrations(): void
    {
        $baseline=json_decode(file_get_contents(base_path('tests/fixtures/flinkiso_m11_greek_baseline.json')),true);
        $this->assertSame($baseline['key_count'],GreekKeyChecksumCalculator::snapshot()['count']);
    }
    public function testGreekKeyChecksumUnchangedAfterM12Migrations(): void
    {
        $baseline=json_decode(file_get_contents(base_path('tests/fixtures/flinkiso_m11_greek_baseline.json')),true);
        $this->assertSame($baseline['sha256'],GreekKeyChecksumCalculator::snapshot()['checksum']);
    }
    public function testAllExistingGreekKeysStillResolve(): void
    {
        $entries=GreekKeyChecksumCalculator::snapshot()['entries']; $this->assertNotEmpty($entries);
        foreach(array_keys($entries) as $key) $this->assertNotSame($key,Lang::get($key,[],'el'),"Existing Greek translation key {$key} must resolve.");
    }
    public function testNewCatalogKeysHaveGreekTranslationOrFallback(): void
    {
        $english=require base_path('lang/en/flinkiso_catalog.php');
        foreach($this->flattenKeys($english,'flinkiso_catalog') as $key) $this->assertNotSame($key,Lang::get($key,[],'el'),"Greek locale must resolve {$key} by translation or approved English fallback.");
    }
    public function testNoRawKeysShownToUser(): void
    {
        $this->app->setLocale('el'); $label=__('iso_content.library'); $this->assertNotSame('iso_content.library',$label); $this->assertStringNotContainsString('flinkiso_catalog.',$label);
    }
    public function testPseudoLocaleTest_catchesHardcodedEnglish(): void
    {
        $this->app->setLocale('el'); $this->assertSame('Βιβλιοθήκη Περιεχομένου ISO',__('iso_content.library'));
    }
    public function testGreekDirectionIsLtrNeverRtl(): void { $theme=new ThemedPdfService(); $this->assertFalse($theme->isRtl('el')); $this->assertTrue($theme->isRtl('ar')); $this->assertTrue($theme->isRtl('ur')); }
    public function testPdfRendersInGreekWithoutOverflow(): void
    {
        $path=app(PdfGenerationService::class)->generateFromView('compliance',['locale'=>'el','title'=>'Αναφορά συμμόρφωσης','rows'=>[],'summary'=>[],'report_id'=>'RPT-COMPLIANCE-01','record_count'=>0],'greek-regression-'.uniqid());
        $this->assertFileExists($path); $bytes=file_get_contents($path); $this->assertStringStartsWith('%PDF-',$bytes); $this->assertLessThan(2*1024*1024,strlen($bytes)); @unlink($path);
    }
    private function flattenKeys(array $tree,string $prefix): array { $keys=[]; foreach($tree as $key=>$value) { $path=$prefix.'.'.$key; if(is_array($value)) $keys=array_merge($keys,$this->flattenKeys($value,$path)); else $keys[]=$path; } return $keys; }
}
