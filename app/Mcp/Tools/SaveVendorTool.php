<?php

namespace App\Mcp\Tools;

use App\Models\Vendor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('save_vendor')]
#[Title('Add or change a vendor')]
#[Description('Adds a vendor (someone the studio pays), or changes one given its vendor_id: name, legal name for the 1099, email, mailing address, whether they get a 1099 and which form (nec for contractors and services, misc for rent), notes. A new or renamed vendor takes on every expense with exactly its name that has no vendor yet. Corporations generally don\'t get a 1099 (attorneys always do); the W-9 says which they are — W-9s are uploaded in the app, and tax ID numbers are never entered. Needs the Expenses permission.')]
class SaveVendorTool extends StudioTool
{
    protected ?string $permission = 'expenses';

    public function handle(Request $request): ResponseFactory
    {
        $vendor = $request->get('vendor_id') ? Vendor::find($request->get('vendor_id')) : null;
        $data = $request->validate([
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'name' => [$vendor ? 'sometimes' : 'required', 'string', 'max:255', Rule::unique('vendors', 'name')->ignore($vendor?->id)],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'gets_1099' => ['sometimes', 'boolean'],
            'form_1099' => ['sometimes', 'nullable', Rule::in(array_keys(Vendor::FORMS))],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ], ['name.unique' => 'There\'s already a vendor with that name.']);
        $this->requirePermission($this->actor($request), 'expenses', write: true);

        $fields = collect($data)->only(['name', 'legal_name', 'email', 'address', 'form_1099', 'notes'])->all();
        if (array_key_exists('gets_1099', $data)) {
            $fields['is_1099'] = $data['gets_1099'];
        }
        if (array_key_exists('is_1099', $fields) || array_key_exists('form_1099', $fields)) {
            $is1099 = $fields['is_1099'] ?? $vendor?->is_1099 ?? false;
            $fields['form_1099'] = $is1099 ? ($fields['form_1099'] ?? $vendor?->form_1099 ?? 'nec') : null;
        }
        if (isset($fields['name'])) {
            $fields['name'] = trim($fields['name']);
        }

        $vendor ? $vendor->update($fields) : $vendor = Vendor::create($fields);
        $linked = $vendor->wasRecentlyCreated || $vendor->wasChanged('name') ? $vendor->linkExpensesByName() : 0;

        return Response::structured([
            'vendor' => ['id' => $vendor->id, 'name' => $vendor->name, 'legal_name' => $vendor->legal_name, 'gets_1099' => $vendor->is_1099, 'form_1099' => Vendor::FORMS[$vendor->form_1099] ?? null, 'w9_on_file' => $vendor->has_w9],
            'expenses_linked' => $linked,
            'url' => $this->link('/expenses/vendors'),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'vendor_id' => $schema->integer()->description('The vendor to change (from list_bookkeeping_setup). Leave out to add one.'),
            'name' => $schema->string()->description('The name as it shows on expenses, e.g. "Madhouse Films". Required for a new vendor.'),
            'legal_name' => $schema->string()->description('The legal name for the 1099, if different.'),
            'email' => $schema->string()->description('Their email.'),
            'address' => $schema->string()->description('Their mailing address.'),
            'gets_1099' => $schema->boolean()->description('Whether they get a 1099.'),
            'form_1099' => $schema->string()->enum(array_keys(Vendor::FORMS))->description('nec (contractors, services) or misc (rent, other). Defaults to nec.'),
            'notes' => $schema->string()->description('A note.'),
        ];
    }
}
