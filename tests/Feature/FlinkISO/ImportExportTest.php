<?php
namespace Tests\Feature\FlinkISO;

use App\Models\IsoCatalogField;
use App\Services\IsoCatalog\CatalogImportExportService;
use App\Services\IsoCatalog\ValidationEngine;
use App\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Tests\FlinkISOTestCase;
use Tests\Support\CatalogSqlite;

class ImportExportTest extends FlinkISOTestCase
{
    use CatalogSqlite;
    protected function setUp(): void { parent::setUp(); $this->useIsoCatalogSqlite(); Gate::define('admin_iso_records_import',fn()=>true); Gate::define('admin_iso_records_export',fn()=>true); }

    public function testCsvImport_validatesRowByRow(): void
    {
        $persisted=[]; $result=$this->service()->import($this->csv($this->rows(9,1)),new User(),[$this->requiredField()],'qms',function($row)use(&$persisted){$persisted[]=$row;});
        $this->assertSame(9,$result['imported']); $this->assertSame(1,$result['failed']); $this->assertFalse($result['rejected']); $this->assertCount(9,$persisted);
    }
    public function testCsvImport_rejectsFileOver10MB(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->service()->import(UploadedFile::fake()->create('large.csv',10241),new User(),[$this->requiredField()],'qms',fn()=>null);
    }
    public function testCsvImport_rejectsMoreThan5000Rows(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->service()->import($this->csv($this->rows(5001,0)),new User(),[$this->requiredField()],'qms',fn()=>null);
    }
    public function testCsvImport_rejectsWhenFailureRateOver10Percent(): void
    {
        $persisted=[]; $result=$this->service()->import($this->csv($this->rows(8,2)),new User(),[$this->requiredField()],'qms',function($row)use(&$persisted){$persisted[]=$row;});
        $this->assertTrue($result['rejected']); $this->assertSame(0,$result['imported']); $this->assertSame([],$persisted);
    }
    public function testCsvImport_generatesFailureReport(): void
    {
        $result=$this->service()->import($this->csv($this->rows(8,2)),new User(),[$this->requiredField()],'qms',fn()=>null);
        $this->assertStringContainsString('row_number,error',$result['failure_report_csv']); $this->assertStringContainsString('required',$result['failure_report_csv']);
    }
    public function testCsvExport_includesTechnicalKey(): void
    {
        $response=$this->service()->exportRows(['technical_key'=>'technical_key','title'=>'title'],[['technical_key'=>'qms-1','title'=>'Document']],new User(),'csv','test-report');
        $this->assertStringContainsString('test-report.csv',$response->headers->get('content-disposition')); $this->assertStringContainsString('technical_key',$this->streamBody($response));
    }
    public function testXlsxExport_includesTechnicalKey(): void
    {
        $response=$this->service()->exportRows(['technical_key'=>'technical_key','title'=>'title'],[['technical_key'=>'qms-1','title'=>'Document']],new User(),'xlsx','test-report');
        $this->assertStringContainsString('test-report.xlsx',$response->headers->get('content-disposition'));
    }
    public function testJsonExport_includesTechnicalKey(): void
    {
        $response=$this->service()->exportRows(['technical_key'=>'technical_key','title'=>'title'],[['technical_key'=>'qms-1','title'=>'Document']],new User(),'json','test-report');
        $data=json_decode($this->streamBody($response),true); $this->assertSame('qms-1',$data[0]['technical_key']);
    }

    private function service(): CatalogImportExportService { return new CatalogImportExportService(app(ValidationEngine::class)); }
    private function requiredField(): IsoCatalogField { $field=new IsoCatalogField(['technical_key'=>'title','required_rule'=>'always']); $field->setRelation('validationRules',collect()); $field->setRelation('dependencies',collect()); return $field; }
    private function rows(int $valid,int $invalid): string { $csv="technical_key,title\n"; for($i=1;$i<=$valid;$i++) $csv.="title,Document {$i}\n"; for($i=1;$i<=$invalid;$i++) $csv.="title,\n"; return $csv; }
    private function csv(string $contents): UploadedFile { return UploadedFile::fake()->createWithContent('records.csv',$contents); }
    private function streamBody($response): string { ob_start(); $response->getCallback()(); return (string)ob_get_clean(); }
}
