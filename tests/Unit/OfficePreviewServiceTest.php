<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\OfficePreviewService;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class OfficePreviewServiceTest extends TestCase
{
    private const W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    private const S = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ext-zip not installed.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
    }

    public function testWordParagraphsListsAndTables(): void
    {
        $path = $this->zip(['word/document.xml' => '<w:document ' . self::W . '><w:body>'
            . '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Memo</w:t></w:r></w:p>'
            . '<w:p><w:pPr><w:tabs><w:tab w:val="left"/></w:tabs></w:pPr><w:r><w:t>Dear </w:t></w:r><w:r><w:t>all</w:t><w:br/><w:t>Hi</w:t></w:r><w:del><w:r><w:delText>gone</w:delText></w:r></w:del></w:p>'
            . '<w:p><w:pPr><w:numPr/></w:pPr><w:r><w:t>First</w:t></w:r></w:p>'
            . '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>A</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>B</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            . '</w:body></w:document>']);

        $this->assertSame([
            'blocks' => [
                ['type' => 'heading', 'text' => 'Memo'],
                ['type' => 'text', 'text' => "Dear all\nHi"],
                ['type' => 'item', 'text' => 'First'],
                ['type' => 'table', 'rows' => [['A', 'B']]],
            ],
            'truncated' => false,
        ], (new OfficePreviewService())->word($path));
    }

    public function testExcelValuesGapsAndDates(): void
    {
        $path = $this->zip([
            'xl/workbook.xml' => '<workbook ' . self::S . '><sheets><sheet name="Budget" sheetId="1" r:id="rId1"/><sheet name="Secret" sheetId="2" state="hidden" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/sharedStrings.xml' => '<sst ' . self::S . '><si><t>Item</t></si></sst>',
            'xl/styles.xml' => '<styleSheet ' . self::S . '><cellXfs><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => '<worksheet ' . self::S . '><sheetData>'
                . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="C1"><v>12.5</v></c></row>'
                . '<row r="2"><c r="B2" s="1"><v>46023</v></c></row></sheetData></worksheet>',
        ]);

        $this->assertSame([
            'sheets' => [['name' => 'Budget', 'rows' => [['Item', '', '12.5'], ['', '1 Jan 2026', '']]]],
            'truncated' => false,
        ], (new OfficePreviewService())->excel($path));
    }

    public function testUnreadableOrUnsafeFilesGiveNoPreview(): void
    {
        $service = new OfficePreviewService();

        $this->assertNull($service->word($this->zip(['word/document.xml' => '<!DOCTYPE x [<!ENTITY a "b">]><x>&a;</x>'])));
        $this->assertNull($service->word($this->zip(['word/document.xml' => '<broken'])));
        $this->assertNull($service->excel($this->zip(['readme.txt' => 'x'])));
        $this->assertNull($service->word(__FILE__));
    }

    /**
     * @param array<string, string> $entries
     */
    private function zip(array $entries): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'dts');
        $this->tmpFiles[] = $tmp;
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $tmp;
    }
}
