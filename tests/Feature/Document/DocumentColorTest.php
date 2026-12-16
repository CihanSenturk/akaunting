<?php

namespace Tests\Feature\Document;

use App\Jobs\Document\CreateDocument;
use App\Models\Document\Document;
use Tests\Feature\FeatureTestCase;

/**
 * A document without a colour of its own, such as one created before colours were
 * stored per document or by a path that sends none, used to be shown with no colour
 * at all, and its edit form offered the picker's own green, which was saved with the
 * form. It must follow the colour in the settings instead.
 */
class DocumentColorTest extends FeatureTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        setting(['invoice.color' => '#3f51b5'])->save();
    }

    public function testItShouldShowTheSettingColourOnAnInvoiceWithoutAColour(): void
    {
        $invoice = $this->createInvoice(null);

        $this->loginAs()
            ->get(route('invoices.show', $invoice->id))
            ->assertStatus(200)
            ->assertSee('background-color:#3f51b5 !important', false);
    }

    public function testItShouldPrintAnInvoiceWithoutAColourInTheSettingColour(): void
    {
        $invoice = $this->createInvoice(null);

        $this->loginAs()
            ->get(route('invoices.print', $invoice->id))
            ->assertStatus(200)
            ->assertSee('background-color:#3f51b5 !important', false);
    }

    public function testItShouldOfferTheSettingColourWhenEditingAnInvoiceWithoutAColour(): void
    {
        $invoice = $this->createInvoice(null);

        $this->loginAs()
            ->get(route('invoices.edit', $invoice->id))
            ->assertStatus(200)
            ->assertSee('value="#3f51b5"', false);
    }

    public function testItShouldKeepTheColourOfAnInvoiceThatHasOne(): void
    {
        $invoice = $this->createInvoice('blue-500');

        $this->loginAs()
            ->get(route('invoices.show', $invoice->id))
            ->assertStatus(200)
            ->assertSee('background-color:#006ea6 !important', false)
            ->assertDontSee('background-color:#3f51b5 !important', false);

        $this->loginAs()
            ->get(route('invoices.edit', $invoice->id))
            ->assertStatus(200)
            ->assertSee('value="#006ea6"', false);
    }

    protected function createInvoice(?string $color): Document
    {
        $invoice = $this->dispatch(new CreateDocument(Document::factory()->invoice()->items()->raw()));

        $invoice->color = $color;
        $invoice->save();

        return $invoice->fresh();
    }
}
