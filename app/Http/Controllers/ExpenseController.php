<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ServesPrivateFile;
use App\Models\Account;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\PlaidDismissal;
use App\Services\Posting\ExpensePoster;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ExpenseController extends Controller
{
    use ServesPrivateFile;

    public function index(Request $request)
    {
        return Expense::query()
            ->with(['category', 'project', 'tax'])
            ->when($request->search, fn ($q) => $q->where('name', 'like', '%'.$request->search.'%'))
            ->when($request->project_id, fn ($q) => $q->where('project_id', $request->project_id))
            ->when($request->billing_status, fn ($q) => $q->where('billing_status', $request->billing_status))
            ->orderByDesc('date')
            ->get();
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $splits = $this->validatedSplits($request, (float) $data['amount']);
        if ($splits) {
            $data['is_billable'] = false; // a split cost is the studio's, never billed
        }

        if (! empty($data['is_billable']) && empty($data['project_id'])) {
            abort(422, 'A billable expense must be tied to a project.');
        }

        if ($request->hasFile('receipt')) {
            $data['receipt_path'] = $request->file('receipt')->store('expense-receipts', config('filesystems.private_disk'));
            $data['receipt_filename'] = $request->file('receipt')->getClientOriginalName();
        }

        // Nearly everything is charged to the Capital One card.
        $data['paid_from_account_id'] ??= Account::forKey('capital_one_card')->id;

        $expense = DB::transaction(function () use ($data, $splits) {
            $expense = Expense::create($data);
            $this->saveSplits($expense, $splits);

            return $expense;
        });

        return $expense->load(['category', 'project', 'tax', 'splits.company:id,name']);
    }

    public function update(Request $request, Expense $expense)
    {
        abort_unless($expense->billing_status === 'unbilled', 422, 'Billed expenses cannot be edited -- detach from the invoice first.');

        $data = $this->validated($request, $expense);
        $splits = $request->has('splits') ? $this->validatedSplits($request, (float) ($data['amount'] ?? $expense->amount)) : null;
        if ($splits) {
            $data['is_billable'] = false;
        }

        $isBillable = $data['is_billable'] ?? $expense->is_billable;
        $projectId = $data['project_id'] ?? $expense->project_id;
        if ($isBillable && ! $projectId) {
            abort(422, 'A billable expense must be tied to a project.');
        }

        if ($request->hasFile('receipt')) {
            if ($expense->receipt_path) {
                Storage::disk(config('filesystems.private_disk'))->delete($expense->receipt_path);
            }
            $data['receipt_path'] = $request->file('receipt')->store('expense-receipts', config('filesystems.private_disk'));
            $data['receipt_filename'] = $request->file('receipt')->getClientOriginalName();
        }

        DB::transaction(function () use ($expense, $data, $splits) {
            $expense->update($data);
            if ($splits !== null) {
                $this->saveSplits($expense, $splits);
            }
        });

        return $expense->fresh()->load(['category', 'project', 'tax', 'splits.company:id,name']);
    }

    public function destroy(Expense $expense)
    {
        abort_unless($expense->billing_status === 'unbilled', 422, 'Billed expenses cannot be deleted -- detach from the invoice first.');

        if ($expense->receipt_path) {
            Storage::disk(config('filesystems.private_disk'))->delete($expense->receipt_path);
        }

        // A bank charge deleted here stays deleted: the feed skips it.
        if ($expense->plaid_transaction_id) {
            PlaidDismissal::firstOrCreate(['transaction_id' => $expense->plaid_transaction_id]);
        }

        $expense->delete();

        return response()->noContent();
    }

    // Receipts are private (they carry card numbers, addresses and the
    // like): only someone with the expenses permission gets one.
    public function receipt(Expense $expense)
    {
        abort_unless($expense->receipt_path, 404);

        return $this->respondWithPrivateFile(config('filesystems.private_disk'), $expense->receipt_path, $expense->receipt_filename);
    }

    public function attachToInvoice(Request $request, Expense $expense)
    {
        abort_unless($expense->billing_status === 'unbilled', 422, 'This expense is already attached to an invoice.');

        $data = $request->validate([
            'invoice_id' => ['required', Rule::exists('invoices', 'id')],
        ]);

        $invoice = Invoice::findOrFail($data['invoice_id']);
        abort_unless($invoice->status === 'draft', 422, 'Expenses can only be attached to a draft invoice.');

        $expense->attachToInvoice($invoice);

        return $expense->fresh()->load(['category', 'project', 'tax']);
    }

    public function detachFromInvoice(Expense $expense)
    {
        abort_if($expense->billing_status === 'billed_and_paid', 422, 'A paid expense cannot be detached.');
        abort_if($expense->billing_status === 'unbilled', 422, 'This expense is not attached to an invoice.');

        $expense->detachFromInvoice();

        return $expense->fresh()->load(['category', 'project', 'tax']);
    }

    // A split across clients, sent from the form as JSON (it rides along
    // with the receipt upload): [{company_id, amount}], each client once,
    // adding up to the expense to the cent. A null company_id is the
    // Not billed share (at most one). An empty list is no split.
    private function validatedSplits(Request $request, float $total): array
    {
        $splits = json_decode((string) $request->input('splits', '[]'), true);
        abort_unless(is_array($splits), 422, 'The split could not be read.');

        $validator = Validator::make(['splits' => $splits], [
            'splits' => ['array', 'max:100'],
            'splits.*.company_id' => ['present', 'nullable', 'integer', 'distinct', 'exists:companies,id'],
            'splits.*.amount' => ['required', 'numeric', 'min:0.01'],
        ], ['splits.*.company_id.distinct' => 'Each client can only be in the split once.']);
        $validator->after(function ($validator) use ($splits, $total) {
            if (count(array_filter($splits, fn ($s) => is_array($s) && ($s['company_id'] ?? null) === null)) > 1) {
                $validator->errors()->add('splits', 'Only one Not billed share per split.');
            }
            $sum = round(array_sum(array_column($splits, 'amount')), 2);
            if ($splits && abs($sum - round($total, 2)) > 0.004) {
                $validator->errors()->add('splits', sprintf('The split adds up to $%s, not the expense\'s $%s.', number_format($sum, 2), number_format($total, 2)));
            }
        });
        $validator->validate();

        return $splits;
    }

    // Replaces the split, then brings the ledger in step inside the same
    // transaction: a change to the split alone doesn't touch the expense
    // row, so nothing else would repost it, and a refusal (a locked period)
    // undoes the split too.
    private function saveSplits(Expense $expense, array $splits): void
    {
        $expense->splits()->delete();
        foreach ($splits as $split) {
            $expense->splits()->create(['company_id' => $split['company_id'] ?? null, 'amount' => round((float) $split['amount'], 2)]);
        }
        app(ExpensePoster::class)->sync($expense);
    }

    private function validated(Request $request, ?Expense $expense = null): array
    {
        return $request->validate([
            'name' => [$expense ? 'sometimes' : 'required', 'string', 'max:255'],
            // Negative: money back (a vendor's refund or credit).
            'amount' => [$expense ? 'sometimes' : 'required', 'numeric', 'not_in:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'category_id' => ['nullable', 'exists:expense_categories,id'],
            'project_id' => ['nullable', 'exists:projects,id'],
            'vendor_id' => ['nullable', 'exists:vendors,id'],
            'is_billable' => ['boolean'],
            'markup_percent' => ['nullable', 'numeric', 'min:0'],
            'tax_id' => ['nullable', 'exists:taxes,id'],
            'date' => [$expense ? 'sometimes' : 'required', 'date'],
            'is_recurring' => ['boolean'],
            'recurrence_interval' => ['nullable', 'in:weekly,monthly,quarterly,yearly'],
            'source_label' => ['nullable', 'string', 'max:255'],
            // The card or bank account it was paid from. Not Payroll
            // Clearing: only the Bonsai import's pay runs go there (a pay run
            // now is Bookkeeping's Payroll entry) -- though one of those keeps
            // it when edited.
            'paid_from_account_id' => [
                'nullable', 'integer', Rule::exists('accounts', 'id')->whereIn('type', [Account::ASSET, Account::LIABILITY])->where('is_active', true),
                function ($attribute, $value, $fail) use ($expense) {
                    $clearing = Account::where('system_key', 'payroll_clearing')->value('id');
                    if ($clearing && (int) $value === (int) $clearing && (int) $expense?->paid_from_account_id !== (int) $clearing) {
                        $fail('Payroll Clearing is only for pay runs imported from Bonsai. Record a pay run with Payroll in Bookkeeping.');
                    }
                },
            ],
        ]);
    }
}
