<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// A site on a shared hosting server, and the client it's for (null: Not
// billed -- ours, or a brand guide hosted free).
class HostingServerSite extends Model
{
    protected $fillable = ['hosting_server_id', 'name', 'company_id'];

    public function server(): BelongsTo
    {
        return $this->belongsTo(HostingServer::class, 'hosting_server_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
