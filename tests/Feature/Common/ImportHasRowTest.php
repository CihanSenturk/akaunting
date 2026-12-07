<?php

namespace Tests\Feature\Common;

use App\Exports\Settings\Categories as CategoriesExport;
use App\Imports\Purchases\RecurringBills\Sheets\RecurringBills;
use App\Imports\Sales\Customers\Sheets\Customers;
use App\Imports\Sales\RecurringInvoices\Sheets\RecurringInvoices;
use App\Imports\Settings\Categories;
use App\Models\Common\Contact;
use App\Models\Document\Document;
use App\Models\Setting\Category;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Excel as ExcelType;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Feature\FeatureTestCase;

class ImportHasRowTest extends FeatureTestCase
{
    /**
     * An import reads the rows it already has once, where it read the whole table again for every row of the file
     * (Sentry 1V2V on the customers sheet). A row the file has twice is still taken once, as the import saves each
     * row before it reads the next one.
     */
    public function testItShouldReadTheRowsTheImportAlreadyHasOnce()
    {
        $this->loginAs();

        Contact::factory()->customer()->create([
            'company_id' => $this->company->id,
            'name' => 'Existing customer',
            'email' => 'existing@example.com',
        ]);

        $sheet = new Customers();

        $rows = [
            ['type' => 'customer', 'name' => 'Existing customer', 'email' => 'existing@example.com'],
            ['type' => 'customer', 'name' => 'New customer', 'email' => 'new@example.com'],
            ['type' => 'customer', 'name' => 'Customer without email', 'email' => null],
            ['type' => 'customer', 'name' => 'New customer', 'email' => 'new@example.com'],
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();

        $answers = array_map(fn (array $row) => $sheet->hasRow($row), $rows);

        $queries = count(DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertSame([true, false, false, true], $answers);
        $this->assertSame(1, $queries);
    }

    /**
     * The categories sheet read the whole table again for every row (Sentry C9: 216 times on a restore). A
     * sub-category matches only the same one under the same parent, and a row the file has twice is taken once.
     */
    public function testItShouldReadTheCategoriesTheImportAlreadyHasOnce()
    {
        $this->loginAs();

        $parent = Category::factory()->expense()->create(['company_id' => $this->company->id, 'name' => 'Parent', 'code' => 'P1']);
        $child = Category::factory()->expense()->create(['company_id' => $this->company->id, 'name' => 'Child', 'code' => 'C1', 'parent_id' => $parent->id]);

        $sheet = new Categories();

        $rows = [
            ['name' => 'Parent', 'type' => 'expense', 'code' => 'P1', 'description' => $parent->description, 'parent_id' => null],
            ['name' => 'Child', 'type' => 'expense', 'code' => 'C1', 'description' => $child->description, 'parent_id' => $parent->id],
            // The same name under another parent is another category
            ['name' => 'Child', 'type' => 'expense', 'code' => 'C1', 'description' => $child->description, 'parent_id' => null],
            ['name' => 'New', 'type' => 'expense', 'code' => 'N1', 'description' => null, 'parent_id' => null],
            ['name' => 'New', 'type' => 'expense', 'code' => 'N1', 'description' => null, 'parent_id' => null],
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();

        $answers = array_map(fn (array $row) => $sheet->hasRow($row), $rows);

        $queries = count(DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertSame([true, true, false, false, true], $answers);
        $this->assertSame(1, $queries);
    }

    /**
     * A file of categories still goes back to its parents, and the same file imported again adds nothing.
     */
    public function testItShouldLinkTheSubCategoriesOfAFileToTheirParents()
    {
        $this->loginAs();

        $parent = Category::factory()->expense()->create(['company_id' => $this->company->id, 'name' => 'Parent']);
        $child = Category::factory()->expense()->create(['company_id' => $this->company->id, 'name' => 'Child', 'parent_id' => $parent->id]);
        $grandchild = Category::factory()->expense()->create(['company_id' => $this->company->id, 'name' => 'Grandchild', 'parent_id' => $child->id]);

        $file = tempnam(sys_get_temp_dir(), 'categories-import') . '.xlsx';

        file_put_contents($file, Excel::raw(new CategoriesExport([$parent->id, $child->id, $grandchild->id]), ExcelType::XLSX));

        try {
            $count = Category::withSubCategory()->count();

            // Importing what is there adds nothing
            Excel::import(new Categories(), $file);

            $this->assertSame($count, Category::withSubCategory()->count());

            DB::table('categories')->whereIn('id', [$parent->id, $child->id, $grandchild->id])->delete();

            Excel::import(new Categories(), $file);

            $parent_id = Category::withSubCategory()->where('name', 'Parent')->value('id');
            $child_id = Category::withSubCategory()->where('name', 'Child')->value('id');

            $this->assertNotNull($parent_id);
            $this->assertSame($parent_id, Category::withSubCategory()->where('name', 'Child')->value('parent_id'));
            $this->assertSame($child_id, Category::withSubCategory()->where('name', 'Grandchild')->value('parent_id'));
            $this->assertSame(1, Category::withSubCategory()->where('name', 'Parent')->count());
        } finally {
            @unlink($file);
        }
    }

    /**
     * @dataProvider recurringSheets
     */
    public function testItShouldReadTheRecurringDocumentsTheImportAlreadyHasOnce(string $type, string $sheet_class)
    {
        $this->loginAs();

        $real_type = str_replace('-recurring', '', $type);

        $document = Document::factory()->{$real_type}()->create(['company_id' => $this->company->id]);

        // The recurring documents have their own type, the factory state of them builds a request, not a record
        $document->update(['type' => $type, 'document_number' => 'REC-0001']);
        $document->createRecurring(['recurring_frequency' => 'daily', 'recurring_limit_count' => 7]);

        // A document of the same number that is not recurring is not what the sheet compares with
        Document::factory()->{$real_type}()->create(['company_id' => $this->company->id, 'document_number' => 'DOC-0002']);

        $sheet = new $sheet_class();

        $rows = [
            ['type' => $type, 'document_number' => 'REC-0001'],
            ['type' => $type, 'document_number' => 'DOC-0002'],
            ['type' => $type, 'document_number' => 'REC-0003'],
            ['type' => $type, 'document_number' => 'REC-0003'],
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();

        $answers = array_map(fn (array $row) => $sheet->hasRow($row), $rows);

        $queries = count(DB::getQueryLog());

        DB::disableQueryLog();

        $this->assertSame([true, false, false, true], $answers);
        $this->assertSame(1, $queries);
    }

    public static function recurringSheets(): array
    {
        return [
            'recurring invoices' => [Document::INVOICE_RECURRING_TYPE, RecurringInvoices::class],
            'recurring bills' => [Document::BILL_RECURRING_TYPE, RecurringBills::class],
        ];
    }
}
