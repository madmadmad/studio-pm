<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class StudioProfile extends Model
{
    protected $fillable = [
        'name', 'address', 'email', 'phone', 'website', 'payment_instructions',
        'proposal_disclaimer', 'proposal_about_heading', 'proposal_about', 'proposal_email_message', 'invoice_email_message', 'client_update_message', 'email_templates', 'sales_tax_name', 'sales_tax_rate',
    ];

    protected $casts = [
        'sales_tax_rate' => 'decimal:3',
        'email_templates' => 'array',
        'contract_updated_at' => 'datetime',
    ];

    // Where the contract is stored stays on the server; pages get
    // contractSummary() instead.
    protected $hidden = ['contract_path'];

    // Settings' contract row: whether there is one, its name and date.
    public function contractSummary(): array
    {
        return [
            'has_contract' => (bool) $this->contract_path,
            'contract_filename' => $this->contract_path ? $this->contract_filename : null,
            'contract_updated_at' => $this->contract_path ? $this->contract_updated_at?->toIso8601String() : null,
        ];
    }

    // What the client's download is called: "<Studio> Contract.pdf" or the uploaded name.
    public function contractDownloadName(): string
    {
        return $this->contract_filename ?: 'Contract.pdf';
    }

    // Singleton -- the app only ever has one studio to represent, so there's
    // always exactly one row rather than a set the user picks from. A new
    // one starts from the config defaults for the disclaimer, the proposal
    // and invoice emails, and tax.
    public static function current(): self
    {
        return static::query()->firstOrCreate([], [
            'proposal_disclaimer' => config('proposals.default_disclaimer'),
            'proposal_about' => config('proposals.default_about'),
            'proposal_email_message' => config('proposals.email_template'),
            'invoice_email_message' => config('invoicing.email_template'),
            'client_update_message' => config('client_updates.default_message'),
            'sales_tax_name' => config('invoicing.sales_tax.name'),
            'sales_tax_rate' => config('invoicing.sales_tax.rate'),
        ]);
    }

    // The bundled lockup, used until one's uploaded in Settings.
    public const DEFAULT_LOGO = '/images/studio-lockup.svg';

    public const DEFAULT_LOGO_DARK = '/images/studio-lockup-rev.svg';

    public const DEFAULT_LOGO_PNG = '/images/studio-lockup.png';

    // The logo for light backgrounds, as a URL path.
    public function logoUrl(): string
    {
        return $this->logo_path ? Storage::disk(config('filesystems.public_disk'))->url($this->logo_path) : self::DEFAULT_LOGO;
    }

    // For dark backgrounds: the uploaded reversed one; else, with a custom
    // logo, that same logo (better than the bundled lockup); else the
    // bundled reversed lockup.
    public function logoDarkUrl(): string
    {
        return match (true) {
            (bool) $this->logo_dark_path => Storage::disk(config('filesystems.public_disk'))->url($this->logo_dark_path),
            (bool) $this->logo_path => $this->logoUrl(),
            default => self::DEFAULT_LOGO_DARK,
        };
    }

    // The PNG for emails (an absolute URL) ...
    public function logoPngUrl(): string
    {
        return $this->logo_png_path ? url(Storage::disk(config('filesystems.public_disk'))->url($this->logo_png_path)) : url(self::DEFAULT_LOGO_PNG);
    }

    // ... and for PDFs: the image itself, as a data URI -- the logo may be
    // in a bucket, not on this server's disk, and the PDF renderer doesn't
    // fetch over the network.
    public function logoPngSrc(): string
    {
        $png = $this->logo_png_path
            ? Storage::disk(config('filesystems.public_disk'))->get($this->logo_png_path)
            : null;
        $png ??= file_get_contents(public_path(ltrim(self::DEFAULT_LOGO_PNG, '/')));

        return 'data:image/png;base64,'.base64_encode($png);
    }

    // The studio's name for correspondence (email subjects, the mail
    // template), from Settings.
    public static function brandName(): string
    {
        return static::current()->name ?: 'Madhouse Studio';
    }

    // The sales tax an invoice takes when "Charge Tax" is switched on, as
    // ['name', 'rate'] -- or null when none is set up (no rate in Settings).
    public function salesTax(): ?array
    {
        return $this->sales_tax_rate !== null
            ? ['name' => $this->sales_tax_name ?: 'Sales tax', 'rate' => (float) $this->sales_tax_rate]
            : null;
    }
}
