<?php

namespace Tests\Feature\Document;

use App\Jobs\Document\CreateDocument;
use App\Models\Document\Document;
use Tests\Feature\FeatureTestCase;

/**
 * The PDF of a document used to load its stylesheet over HTTP from the installation's own
 * URL. On a server that cannot fetch that URL, behind HTTP authentication, with
 * allow_url_fopen off or with an APP_URL it cannot reach, dompdf left the stylesheet out
 * without a word and the PDF came out unstyled. Remote loading is turned off here to stand
 * in for such a server.
 */
class DocumentPdfStylesheetTest extends FeatureTestCase
{
    public function testItShouldStyleTheInvoicePdfWithoutFetchingTheStylesheetOverHttp(): void
    {
        config(['dompdf.options.enable_remote' => false]);

        // dompdf takes each page apart once it is drawn, so the colours are collected while it draws them
        $colours = [];

        $pdf = app('dompdf.wrapper');
        $pdf->getDomPDF()->setCallbacks([[
            'event' => 'begin_frame',
            'f'     => function ($frame) use (&$colours) {
                if ($frame->get_node()->nodeName === 'p') {
                    $colours[] = $frame->get_style()->color['hex'];
                }
            },
        ]]);

        // The download makes its PDF through the container, so it is handed this one
        $this->app->instance('dompdf.wrapper', $pdf);

        $invoice = $this->dispatch(new CreateDocument(Document::factory()->invoice()->items()->raw()));

        $this->loginAs()
            ->get(route('invoices.pdf', $invoice->id))
            ->assertOk();

        // print.css gives the paragraphs of the template #424242, where dompdf's own colour is black.
        // dompdf adds the opacity to the code.
        $this->assertNotEmpty($colours);
        $this->assertContains('#424242FF', $colours);
    }

    public function testItShouldKeepTheStylesheetOnTheInvoicePrintPage(): void
    {
        $invoice = $this->dispatch(new CreateDocument(Document::factory()->invoice()->items()->raw()));

        $this->loginAs()
            ->get(route('invoices.print', $invoice->id))
            ->assertOk()
            ->assertSee('.print-template p {', false)
            ->assertDontSee('css/print.css', false);
    }
}
