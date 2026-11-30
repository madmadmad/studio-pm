<?php

namespace App\Mcp\Tools;

use App\Enums\PaymentTerms;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceCategory;
use App\Models\StudioProfile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

// A new invoice for a client, always a DRAFT -- as the Invoices page's New
// invoice makes one (InvoiceController::store), for the simple case: typed
// line items, no time entries or expenses. It can repeat (hosting): the
// draft is the first invoice of the series, issued when the client should
// next be billed; sending it in the app starts the series from there, and
// until then it makes no copies (CreateRepeatInvoices skips drafts).
#[Name('create_invoice_draft')]
#[Title('Draft an invoice')]
#[Description('Saves a new invoice for a client as a DRAFT. It is never sent: someone reviews and sends it in the app. Give the line items (each a description and an amount in dollars). Pick what it\'s for: project work goes on one of the client\'s projects (project_id) with no category; hosting is category "Hosting"; costs the studio pays and bills on to Madhouse Films at cost (its share of Google Workspace, Slack, Harvest, accounting...) are category "Shared Costs", with no project. For a repeating invoice (hosting), set repeat to "yearly" or "monthly" and issued_on to the date the client should next be billed: the draft is the first invoice of the series, and sending it in the app starts the repeat from there. Needs the Invoices permission. Returns the draft with its number and a link to it in the app.')]
class CreateInvoiceDraftTool extends StudioTool
{
    public function handle(Request $request): ResponseFactory
    {
        $user = $this->actor($request);
        if (! $user->hasPermission('invoices')) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $company = Company::find($request->get('company_id'));
        $categories = InvoiceCategory::orderBy('name')->pluck('name', 'id');
        $data = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('company_id', $company?->id)],
            'contact_id' => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('company_id', $company?->id)],
            'contact_ids' => ['nullable', 'array'],
            'contact_ids.*' => ['integer', Rule::exists('contacts', 'id')->where('company_id', $company?->id)],
            'category' => ['nullable', 'string', Rule::in($categories->values()->all())],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.details' => ['nullable', 'string'],
            'items.*.amount' => ['required', 'numeric', 'min:0.01'],
            'items.*.taxable' => ['nullable', 'boolean'],
            'tax' => ['nullable', 'boolean'],
            'issued_on' => ['nullable', 'date'],
            'payment_terms' => ['nullable', Rule::enum(PaymentTerms::class)],
            'due_on' => ['nullable', 'date', 'required_if:payment_terms,custom'],
            'repeat' => ['nullable', Rule::in(Invoice::REPEATS)],
        ], [
            'category.in' => 'The category must be one of: '.$categories->implode(', ').'.',
        ]);

        $issuedOn = Carbon::parse($data['issued_on'] ?? today());
        $terms = isset($data['payment_terms']) ? PaymentTerms::from($data['payment_terms']) : $company->effectivePaymentTerms();
        $dueOn = $terms === PaymentTerms::Custom ? Carbon::parse($data['due_on']) : ($terms->dueDateFrom($issuedOn) ?? $issuedOn);
        if ($dueOn->lt($issuedOn)) {
            throw ValidationException::withMessages(['due_on' => 'The due date must be on or after the issue date.']);
        }
        $tax = null;
        // Costs billed on at cost (Shared Costs) carry no sales tax (CPA, Nov 30 2026).
        if (($data['tax'] ?? false) && InvoiceCategory::recoversCosts($categories->search($data['category'] ?? null) ?: null)) {
            throw ValidationException::withMessages(['tax' => "{$data['category']} invoices bill costs on at cost and don't carry sales tax."]);
        }
        if ($data['tax'] ?? false) {
            $tax = StudioProfile::current()->salesTax();
            if (! $tax) {
                throw ValidationException::withMessages(['tax' => 'Set up a sales tax rate in Settings first.']);
            }
        }

        $invoice = DB::transaction(function () use ($data, $company, $categories, $issuedOn, $dueOn, $terms, $tax) {
            $invoice = $company->invoices()->create([
                'project_id' => $data['project_id'] ?? null,
                'category_id' => isset($data['category']) ? $categories->search($data['category']) : null,
                'contact_ids' => $data['contact_ids'] ?? (isset($data['contact_id']) ? [$data['contact_id']] : null),
                'status' => 'draft',
                // Paying online by card is always offered.
                'surcharge' => true,
                'tax_name' => $tax['name'] ?? null,
                'tax_rate' => $tax['rate'] ?? null,
                'issued_on' => $issuedOn,
                'due_on' => $dueOn,
                'payment_terms' => $terms,
            ]);
            if (! empty($data['repeat'])) {
                // Where sending it will start the series (InvoiceController::setRepeat).
                $invoice->update(['repeat' => $data['repeat'], 'next_repeat_on' => Invoice::nextRepeatDate($data['repeat'], $issuedOn)]);
            }
            foreach (array_values($data['items']) as $position => $item) {
                $invoice->items()->create([
                    'description' => $item['description'],
                    'details' => $item['details'] ?? null,
                    'amount' => $item['amount'],
                    'taxable' => (bool) ($item['taxable'] ?? false),
                    'position' => $position,
                ]);
            }

            return $invoice;
        });
        $invoice->load('items', 'project:id,name', 'category:id,name');

        return Response::structured([
            'created' => true,
            'invoice' => [
                'id' => $invoice->id,
                'number' => $invoice->invoice_number,
                'status' => $invoice->status,
                'issued_on' => $invoice->issued_on->toDateString(),
                'due_on' => $invoice->due_on?->toDateString(),
                'total' => $invoice->total(),
                'repeat' => $invoice->repeat,
                'items' => $invoice->items->map(fn ($i) => ['description' => $i->description, 'amount' => (float) $i->amount])->all(),
                'company' => ['id' => $company->id, 'name' => $company->name],
                'project' => $invoice->project ? ['id' => $invoice->project->id, 'name' => $invoice->project->name] : null,
                'category' => $invoice->category?->name,
                'url' => $this->link("/invoices/{$invoice->id}"),
            ],
            'next' => 'Review it in the app and send it from there. This tool never sends invoices.'
                .($invoice->repeat ? " Once sent, it repeats {$invoice->repeat}." : ''),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'company_id' => $schema->integer()->description('The client it\'s for (an ID from list_companies).')->required(),
            'items' => $schema->array()->items($schema->object([
                'description' => $schema->string()->description('The line item, e.g. "Website hosting (mennel.com)".')->required(),
                'details' => $schema->string()->description('More about it, plain text.'),
                'amount' => $schema->number()->description('The line\'s amount in dollars, at least 0.01.')->required(),
                'taxable' => $schema->boolean()->description('Whether sales tax applies to this line (with tax on).'),
            ]))->description('The line items; the invoice total is their sum (plus any tax).')->required(),
            'project_id' => $schema->integer()->description('One of this client\'s projects it\'s for (from list_projects). Only for project work: leave out for Hosting and Shared Costs.'),
            'category' => $schema->string()->description('"Hosting" for hosting; "Shared Costs" for costs billed on to Madhouse Films at cost (its share of shared software, accounting and the like). Leave out for project work.'),
            'contact_ids' => $schema->array()->items($schema->integer())->description('Who at the client it goes to, any number (IDs from list_contacts); the first is who the email greets. Leave out for the client\'s billing contacts.'),
            'contact_id' => $schema->integer()->description('One contact it goes to (or use contact_ids for several).'),
            'issued_on' => $schema->string()->description('The issue date, YYYY-MM-DD. Defaults to today. For a repeating invoice, the date the client should next be billed.'),
            'payment_terms' => $schema->string()->enum(array_column(PaymentTerms::cases(), 'value'))->description('Defaults to the client\'s terms. "custom" needs due_on.'),
            'due_on' => $schema->string()->description('The due date, YYYY-MM-DD, only with payment_terms "custom".'),
            'tax' => $schema->boolean()->description('Charge the studio\'s sales tax on the taxable lines.'),
            'repeat' => $schema->string()->enum(Invoice::REPEATS)->description('Make it a repeating invoice: "yearly" or "monthly". It starts repeating once sent in the app.'),
        ];
    }
}
