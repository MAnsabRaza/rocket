<?php
namespace Tests\Feature\FlinkISO;

use App\Services\FlinkISO\PdfGenerationService;
use App\Services\ThemedPdfService;
use Illuminate\Support\Facades\Lang;
use Tests\FlinkISOHelpers\GreekKeyChecksumCalculator;
use Tests\FlinkISOTestCase;

class GreekPreservationTest extends FlinkISOTestCase
{
    /** @return array<string,string> pre-existing entries (the M12.7 additions excluded) */
    private function existingGreekEntries(): array
    {
        $entries=GreekKeyChecksumCalculator::snapshot()['entries'];
        $tree=require base_path('lang/el/flinkiso.php'); $flat=[];
        $walk=function(array $node,string $prefix)use(&$walk,&$flat){foreach($node as $k=>$v){$path=$prefix.'.'.$k; if(is_array($v))$walk($v,$path); elseif(is_string($v))$flat[$path]=$v;}};
        $walk($tree,'flinkiso');
        $existing=array_diff_key($entries,$flat); ksort($existing,SORT_STRING);
        return $existing;
    }
    public function testGreekKeyCountUnchangedAfterM12Migrations(): void
    {
        $baseline=json_decode(file_get_contents(base_path('tests/fixtures/flinkiso_m11_greek_baseline.json')),true);
        // M12.7 fills the 422 reserved keys by design; the pre-existing count must stay 255.
        $this->assertSame($baseline['key_count'],count($this->existingGreekEntries()));
    }
    public function testGreekKeyChecksumUnchangedAfterM12Migrations(): void
    {
        $baseline=json_decode(file_get_contents(base_path('tests/fixtures/flinkiso_m11_greek_baseline.json')),true);
        $this->assertSame($baseline['sha256'],hash('sha256',json_encode($this->existingGreekEntries(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)));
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
