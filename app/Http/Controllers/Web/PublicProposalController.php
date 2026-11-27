<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Concerns\ServesPrivateFile;
use App\Http\Controllers\Controller;
use App\Models\Proposal;
use App\Models\StudioProfile;
use App\Models\User;
use App\Services\ProposalPdfRenderer;
use App\Support\BrandPalette;
use App\Support\DocumentViews;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class PublicProposalController extends Controller
{
    use ServesPrivateFile;

    public function show(string $token): Response
    {
        $proposal = Proposal::with(['company', 'project', 'items.service'])
            ->where('accept_token', $token)
            ->firstOrFail();

        return Inertia::render('Public/ProposalShow', [
            // Not whether it's been opened, nor who sent it -- the studio's to know.
            'proposal' => $proposal->setAttribute('team', $proposal->teamSection($token))->setAttribute('about', $proposal->aboutSection())->setAttribute('dates', $proposal->documentDates())
                // Its contract: accepting the proposal is agreeing to it.
                ->setAttribute('contract_url', $proposal->contractPath() ? route('proposals.public.contract', $token) : null)
                ->makeHidden(['first_viewed_at', 'last_viewed_at', 'view_count', 'sent_by_user_id']),
            'token' => $token,
            'studio' => StudioProfile::current(),
            // In the client's own color, whoever opens the link.
            'brand' => BrandPalette::for($proposal->company?->brand_color),
        ]);
    }

    // The page, once loaded, saying the client has it open.
    public function viewed(Request $request, string $token): HttpResponse
    {
        DocumentViews::record($request, Proposal::where('accept_token', $token)->firstOrFail());

        return response()->noContent();
    }

    // The download icon on the public page, gated by the same token.
    public function pdf(string $token): HttpResponse
    {
        $proposal = Proposal::with(['company', 'project', 'items'])
            ->where('accept_token', $token)
            ->firstOrFail();

        $name = Str::slug($proposal->title) ?: 'proposal';

        return ProposalPdfRenderer::render($proposal)->download("proposal-{$name}.pdf");
    }

    // The contract this proposal links to (the version its client was sent
    // or accepted), gated by the same token. Opens in the browser.
    public function contract(string $token)
    {
        $proposal = Proposal::where('accept_token', $token)->firstOrFail();
        $path = $proposal->contractPath();
        abort_unless($path, 404);

        return $this->respondWithPrivateFile(config('filesystems.private_disk'), $path, StudioProfile::current()->contractDownloadName());
    }

    // The bio photo of someone in this proposal's team section -- it's
    // private, so the client reaches it only through the proposal's link.
    public function teamPhoto(Request $request, string $token, User $user)
    {
        $proposal = Proposal::where('accept_token', $token)->firstOrFail();
        abort_unless(in_array($user->id, $proposal->team_user_ids ?? [], true) && $user->bio_photo_path, 404);

        return $this->respondWithPhoto($request, $user->bio_photo_path);
    }
}
