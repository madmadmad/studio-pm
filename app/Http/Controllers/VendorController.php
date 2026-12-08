<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ServesPrivateFile;
use App\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

// The vendor list (Expenses → Vendors). A new vendor, or one renamed,
// takes on the past expenses with its name that have no vendor yet.
class VendorController extends Controller
{
    use ServesPrivateFile;

    public function index()
    {
        return Vendor::orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $vendor = Vendor::create($this->validated($request));

        return ['vendor' => $vendor, 'linked' => $vendor->linkExpensesByName()];
    }

    public function update(Request $request, Vendor $vendor)
    {
        $vendor->update($this->validated($request, $vendor));

        return ['vendor' => $vendor, 'linked' => $vendor->wasChanged('name') ? $vendor->linkExpensesByName() : 0];
    }

    // Its expenses stay, without a vendor.
    public function destroy(Vendor $vendor)
    {
        $path = $vendor->w9_path;
        $vendor->delete();
        if ($path) {
            Storage::disk(config('filesystems.private_disk'))->delete($path);
        }

        return response()->noContent();
    }

    // The vendor's W-9 (a PDF or a photo of it), replacing any before.
    public function storeW9(Request $request, Vendor $vendor)
    {
        $request->validate(['w9' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,heic', 'max:10240']]);
        $old = $vendor->w9_path;
        $file = $request->file('w9');
        $vendor->forceFill([
            'w9_path' => $file->store('vendor-w9s', config('filesystems.private_disk')),
            'w9_filename' => $file->getClientOriginalName(),
            'w9_received_at' => now(),
        ])->save();
        if ($old) {
            Storage::disk(config('filesystems.private_disk'))->delete($old);
        }

        return $vendor;
    }

    public function destroyW9(Vendor $vendor)
    {
        if ($vendor->w9_path) {
            Storage::disk(config('filesystems.private_disk'))->delete($vendor->w9_path);
        }
        $vendor->forceFill(['w9_path' => null, 'w9_filename' => null, 'w9_received_at' => null])->save();

        return $vendor;
    }

    public function showW9(Vendor $vendor)
    {
        abort_unless($vendor->w9_path, 404);

        return $this->respondWithPrivateFile(config('filesystems.private_disk'), $vendor->w9_path, $vendor->w9_filename ?: 'W-9.pdf');
    }

    private function validated(Request $request, ?Vendor $vendor = null): array
    {
        $data = $request->validate([
            'name' => [$vendor ? 'sometimes' : 'required', 'string', 'max:255', Rule::unique('vendors', 'name')->ignore($vendor?->id)],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'is_1099' => ['boolean'],
            'form_1099' => ['nullable', Rule::in(array_keys(Vendor::FORMS))],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['name.unique' => 'There’s already a vendor with that name.']);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        if (array_key_exists('is_1099', $data)) {
            $data['form_1099'] = $data['is_1099'] ? ($data['form_1099'] ?? 'nec') : null;
        }

        return $data;
    }
}
