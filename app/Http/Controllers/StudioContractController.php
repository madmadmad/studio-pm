<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ServesPrivateFile;
use App\Models\StudioProfile;
use Illuminate\Http\Request;

// Settings' contract: the PDF every proposal links to (accepting a proposal
// is agreeing to it). Uploading a new one doesn't delete the old: proposals
// already sent keep linking to the version their client got.
class StudioContractController extends Controller
{
    use ServesPrivateFile;

    public function store(Request $request)
    {
        $request->validate(['contract' => ['required', 'file', 'mimes:pdf', 'max:10240']]);
        $file = $request->file('contract');

        $profile = StudioProfile::current();
        $profile->forceFill([
            'contract_path' => $file->store('contracts', config('filesystems.private_disk')),
            'contract_filename' => $file->getClientOriginalName(),
            'contract_updated_at' => now(),
        ])->save();

        return $profile->contractSummary();
    }

    // No contract on proposals from now on (those sent keep theirs).
    public function destroy()
    {
        StudioProfile::current()->forceFill(['contract_path' => null, 'contract_filename' => null, 'contract_updated_at' => now()])->save();

        return response()->noContent();
    }

    // The current one, for staff (Settings' view link).
    public function show()
    {
        $profile = StudioProfile::current();
        abort_unless($profile->contract_path, 404);

        return $this->respondWithPrivateFile(config('filesystems.private_disk'), $profile->contract_path, $profile->contractDownloadName());
    }
}
