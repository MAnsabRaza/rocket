<?php
namespace Tests\Feature\FlinkISO;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/** Guards the frozen 141-field CSV and the corresponding M11 Appendix B table. */
class CatalogConsistencyTest extends TestCase
{
    private function rows(): array
    {
        $file=fopen(__DIR__.'/../../../docs/M11_Field_Dictionary_v1.3.1.csv','rb'); $header=fgetcsv($file); $header[0]=preg_replace('/^\xEF\xBB\xBF/','',$header[0]); $rows=[];
        while(($cells=fgetcsv($file))!==false) if(count($cells)===count($header)) $rows[]=array_combine($header,$cells);
        fclose($file); return $rows;
    }
    public function testCsvMatchesWordAppendixB(): void
    {
        $html=file_get_contents(__DIR__.'/../../../docs/M11_ISO_Catalog_Matrix_v1.3.1_Complete.html'); $dom=new DOMDocument(); @$dom->loadHTML($html); $xpath=new DOMXPath($dom);
        $table=$xpath->query('//p[contains(.,"Appendix B - Complete Field Dictionary")]/following::table[1]')->item(0); $this->assertNotNull($table,'M11 Appendix B table must exist.');
        $keys=[]; foreach($xpath->query('.//tr[position()>1]',$table) as $tr) { $cells=$xpath->query('./td',$tr); if($cells->length<2) continue; $key=trim($cells->item(1)->textContent); if($key!=='') $keys[]=$key; }
        $csv=array_column($this->rows(),'technical_key'); sort($csv); sort($keys); $this->assertSame($csv,$keys);
    }
    public function testAllEnumFieldsHaveLookupSet(): void { foreach($this->rows() as $row) if($row['data_type']==='enum') $this->assertNotSame('',trim($row['lookup_source']),$row['technical_key'].' enum missing lookup'); }
    public function testAllRelationFieldsHaveTarget(): void { foreach($this->rows() as $row) if(str_starts_with($row['data_type'],'relation:')) $this->assertNotSame('',trim($row['lookup_source']),$row['technical_key'].' relation missing target'); }
    public function testNoModuleSpecificFieldDuplicatesCommonField(): void
    {
        $rows=$this->rows(); $keys=array_column($rows,'technical_key'); $this->assertCount(count(array_unique($keys)),$keys,'technical_key must be unique across the frozen catalog');
        $common=[]; foreach($rows as $row) if($row['module']==='ALL') $common[$row['technical_key']]=true;
        foreach($rows as $row) if($row['module']!=='ALL') $this->assertArrayNotHasKey($row['technical_key'],$common,$row['technical_key'].' duplicates a common field.');
    }
    public function testFieldCountIs141(): void { $this->assertCount(141,$this->rows()); $this->assertSame(15,count(array_filter($this->rows(),fn($r)=>$r['module']==='ALL'))); }
}
