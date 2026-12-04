<?php

namespace App\Http\Controllers;

use App\Models\HostingServer;
use App\Models\HostingServerSite;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// Bookkeeping > Hosting > Servers: who each Linode server's cost is for
// -- a client, Not billed, or shared between its sites' clients -- and a
// shared server's sites. The next daily split (hosting:split-linode)
// picks a change up for bills still waiting; split bills stay as they are.
class HostingServerController extends Controller
{
    // Who it's for: a client (with company_id), Not billed, Shared, or
    // null to unassign it again.
    public function update(Request $request, HostingServer $hostingServer)
    {
        $data = $request->validate([
            'assign' => ['present', 'nullable', Rule::in(['client', 'not_billed', 'shared'])],
            'company_id' => ['nullable', 'required_if:assign,client', 'integer', 'exists:companies,id'],
        ]);

        $hostingServer->update([
            'company_id' => $data['assign'] === 'client' ? $data['company_id'] : null,
            'not_billed' => $data['assign'] === 'not_billed',
            'shared' => $data['assign'] === 'shared',
        ]);

        return self::summary($hostingServer->fresh());
    }

    public function storeSite(Request $request, HostingServer $hostingServer)
    {
        abort_unless($hostingServer->shared, 422, 'Only a shared server has sites.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
        ]);

        $hostingServer->sites()->create($data);

        return self::summary($hostingServer->fresh());
    }

    public function updateSite(Request $request, HostingServerSite $hostingServerSite)
    {
        $hostingServerSite->update($request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'company_id' => ['present', 'nullable', 'integer', 'exists:companies,id'],
        ]));

        return self::summary($hostingServerSite->server->fresh());
    }

    public function destroySite(HostingServerSite $hostingServerSite)
    {
        $server = $hostingServerSite->server;
        $hostingServerSite->delete();

        return self::summary($server->fresh());
    }

    public static function summary(HostingServer $server): array
    {
        return [
            ...$server->only('id', 'account', 'linode_id', 'label', 'company_id', 'not_billed', 'shared'),
            'last_billed_on' => $server->last_billed_on?->toDateString(),
            'assigned' => $server->isAssigned(),
            'sites' => $server->sites->map->only('id', 'name', 'company_id')->values(),
        ];
    }
}
