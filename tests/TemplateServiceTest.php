<?php
declare(strict_types=1);
namespace Tests;

use App\Services\{Csv, TemplateService, CsvImporter};
use PHPUnit\Framework\TestCase;

final class TemplateServiceTest extends TestCase
{
    private array $c = ['first_name' => 'Mulenga', 'last_name' => 'Banda', 'phone_e164' => '+260977123456', 'custom_field' => ''];

    public function testRendersVariables(): void
    {
        $r = TemplateService::render('Hi {{first_name}} from {{ business_name }}', $this->c, 'Acme');
        $this->assertSame('Hi Mulenga from Acme', $r['text']);
        $this->assertSame([], $r['unresolved']);
    }

    public function testEmptyValueIsUnresolvedAndBlocks(): void
    {
        $r = TemplateService::render('Ref {{custom_field}}', $this->c, 'Acme');
        $this->assertSame(['custom_field'], $r['unresolved']);
    }

    public function testUnknownVariableDetected(): void
    {
        $this->assertSame(['foo'], TemplateService::unknown('Hello {{first_name}} {{foo}}'));
    }

    public function testCsvFormulaInjectionNeutralised(): void
    {
        foreach (['=1+1', '+1', '-1', '@SUM(A1)'] as $v) { $this->assertSame("'" . $v, Csv::safe($v)); }
        $this->assertSame('Mulenga', Csv::safe('Mulenga'));
    }

    public function testImportConsentNeverInferred(): void
    {
        $known = []; $map = ['first_name' => 0, 'phone' => 1, 'consent' => 2];
        $res = CsvImporter::check(['A', '0977123456', 'yes'], $map, '260', $known, false); // consent not confirmed
        $this->assertSame('unknown', $res['data']['consent']);
        $known = [];
        $res = CsvImporter::check(['A', '0977123456', 'yes'], $map, '260', $known, true);
        $this->assertSame('opted_in', $res['data']['consent']);
        $res = CsvImporter::check(['B', '0977123456', 'yes'], $map, '260', $known, true);
        $this->assertSame('duplicate', $res['status']);
    }
}
