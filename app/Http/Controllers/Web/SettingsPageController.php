<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\PlaidItem;
use App\Models\StudioProfile;
use App\Models\Tag;
use App\Services\EmailTemplates;
use App\Services\PlaidClient;
use Inertia\Inertia;
use Inertia\Response;

class SettingsPageController extends Controller
{
    // Where a bank that signs in on its own site (Capital One) sends the
    // person back while connecting: Settings, where Plaid Link picks up.
    public function bankFeedReturn(): Response
    {
        return $this->index(bankFeedReturn: true);
    }

    public function index(bool $bankFeedReturn = false): Response
    {
        return Inertia::render('Settings/Index', [
            'bankFeedReturn' => $bankFeedReturn,
            'studioProfile' => StudioProfile::current(),
            // The logo's two versions, and which are uploaded (vs the bundled one).
            'logos' => [
                'logo' => StudioProfile::current()->logoUrl(),
                'logo_dark' => StudioProfile::current()->logoDarkUrl(),
                'custom_light' => (bool) StudioProfile::current()->logo_path,
                'custom_dark' => (bool) StudioProfile::current()->logo_dark_path,
            ],
            // The contract proposals link to: whether there is one, its name and date.
            'contract' => StudioProfile::current()->contractSummary(),
            // The notification emails: label, who gets it, placeholders, defaults.
            'emailTemplates' => EmailTemplates::definitions(),
            // Bank feeds, and whether Plaid's keys are in .env at all.
            'plaidItems' => PlaidItem::orderBy('institution_name')->get(),
            'plaidConfigured' => app(PlaidClient::class)->isConfigured(),
            // Project tags, each with how many projects have it.
            'tags' => Tag::withCount('projects')->orderBy('name')->get(),
        ]);
    }
}
