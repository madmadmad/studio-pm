<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\HostingServer;
use App\Services\LinodeBillSplit;
use App\Services\LinodeClient;
use Illuminate\Console\Command;

// Fills Bookkeeping > Hosting > Servers: every server on the Linode
// invoices since --since, each account, added unassigned if new. With
// --seed, servers still unassigned take who they're for from the list
// below (Bill, Dec 2026); after that, the Servers page is where it's kept.
class HostingServers extends Command
{
    protected $signature = 'hosting:servers {--since=2026-01-01 : Servers on invoices from this date on} {--seed : Assign servers still unassigned from the list in this command}';

    protected $description = 'Add the Linode servers on the hosting invoices to the server list.';

    private const NOT_BILLED = false;

    private const SHARED = true;

    // Account => server name => client name, NOT_BILLED or SHARED.
    private const SERVERS = [
        'main' => [
            'RamgeAcres' => 'Ramge Acres',
            'BudgetWraps' => 'Off Contact',
            'budget-wraps' => 'Off Contact',
            'MadhouseDev' => self::NOT_BILLED,
            'development' => self::NOT_BILLED,
            'madmadmad' => self::NOT_BILLED,
            'studio-pm' => self::NOT_BILLED,
            'artscommission' => self::NOT_BILLED,
            'reflective-lighting' => self::NOT_BILLED,
            'ExecutiveAirport' => 'Toledo Lucas County Port Authority',
            'ParkSmart' => 'ParkSmart',
            'parksmart-2025' => 'ParkSmart',
            'mercyskillslab' => 'Mercy College of Ohio',
            'mercy-college' => 'Mercy College of Ohio',
            'creative-financial-partners' => 'Creative Financial Partners',
            'tdc' => 'Toledo Design Collective',
            'clark-fixtures' => 'Clark Fixtures',
            'clark' => 'Clark Fixtures',
            'TMACOG' => 'Toledo Metropolitan Area Council of Governments',
            'lake-erie-west' => 'Toledo Metropolitan Area Council of Governments',
            'cityoftoledo' => 'City of Toledo Communications',
            'cityoftoledo-2026' => 'City of Toledo Communications',
            'tfrd' => 'City of Toledo Communications',
            'ottawahills-new' => 'Village of Ottawa Hills',
            'sn-law' => 'Spengler Nathanson',
            'newtreca' => 'TRECA Digital Academy',
            'healthpartners' => 'Health Partners of Western Ohio',
            'starbound' => 'Starbound Talent',
            'areaofficeonaging' => 'The Area Office on Aging of Northwestern Ohio, Inc.',
            'MGCinc' => 'Maple Grove Companies',
            'hcc-coin' => 'HCC Rare Coins',
            'toledo-diocese' => 'Catholic Diocese of Toledo',
            'cadt' => 'Catholic Diocese of Toledo',
            'byrnepaint' => 'Byrne Paint Company',
            'detroitpubliclibrary' => 'Detroit Public Library',
            'madhouse-dpl-1' => 'Detroit Public Library',
            'dreicor' => 'Dreicor, Inc.',
            'dream-louder' => 'Dream Louder Music',
            'RCOLaw' => "Robison, Curphey & O'Connell, LLC",
            'Mennel-2' => 'Mennel Milling',
            'mennel-milling' => 'Mennel Milling',
            'goodgrief' => 'Good Grief of Northwest Ohio',
            'goodgrief-Ubuntu-20.04-LTS-Di-us-southeast' => 'Good Grief of Northwest Ohio',
            'kotc' => 'Michael Allen',
            'Lennonheads' => 'Lennonheads',
            'hensville-2023' => 'Toledo Mud Hens',
            'gameontoledo' => 'Toledo Mud Hens',
            'game-on' => 'Toledo Mud Hens',
            'pioneer-library' => 'Pioneer Library System',
            'pls' => 'Pioneer Library System',
            'publicworks' => 'Public Works Collaborative',
            'rjschinner' => 'RJ Schinner',
            'gmasep-2024' => 'GM ASEP',
            'Dedicated-Staffing' => 'Dedicated School Staffing',
            'flintarts' => 'Flint Institute of Arts',
            'gtcf' => 'Greater Toledo Community Foundation',
            'SARAIL-2025' => 'SA Rail',
            'manniksmith' => 'The Mannik & Smith Group, Inc.',
            'bionix' => 'Bionix',
            'graphite' => 'Graphite Design + Build',
            'graphitedandb' => 'Graphite Design + Build',
            'humane-society-2025' => 'Toledo Area Humane Society',
            'landbank-2025' => 'Lucas County Land Bank',
            'harbor-2025' => 'Harbor',
            'teco-2025' => 'Toledo Engineering Co., Inc.',
            'acsi-2025' => 'Advanced Control Solutions, Inc.',
            'grosse-pointe-2025' => 'Grosse Pointe Public Library',
            'madhouse-web-1' => self::SHARED,
            'madhouse-data-1' => self::SHARED,
        ],
        // The Andersons' own account: every server theirs.
        'andersons' => ['*' => 'The Andersons Inc.'],
    ];

    // The shared servers' sites (Forge, Dec 2026): site => client name,
    // or null for Not billed (ours, brand guides, hosted free). Test and
    // staging copies, and Dream Louder's site till it's settled, left out.
    private const SITES = [
        'madhouse-web-1' => [
            'barnesaero.guide' => 'Barnes Aerospace',
            'byrnepaint.com' => 'Byrne Paint Company',
            'hcc-coin.com' => 'HCC Rare Coins',
            'mgqinc.com' => 'Maple Grove Companies',
            'kingofthecurb.com' => 'Michael Allen',
            'madmadmad.com' => null,
            'theartscommission.org' => null,
            'artscommission.madhouse.guide' => null,
            'annualreport.toledomuseum.org' => null,
            'annualreport21.toledomuseum.org' => null,
            'bionix.guide' => null,
            'brand.mercycollege.edu' => null,
            'clark.madhouse.guide' => null,
            'compass.madhouse.guide' => null,
            'cove.madhouse.guide' => null,
            'floorcraft.madhouse.guide' => null,
            'healthpartners.madhouse.guide' => null,
            'holla.madhouse.guide' => null,
            'hyson.madhouse.guide' => null,
            'nobarriershousing.madhouse.guide' => null,
            'snlaw.madhouse.guide' => null,
            'tdc.madhouse.guide' => null,
            'tlchb.madhouse.guide' => null,
            'trident.madhouse.guide' => null,
        ],
        'madhouse-data-1' => [
            'cfpohio.com' => 'Creative Financial Partners',
            'creativefinancialpartnersllc.com' => 'Creative Financial Partners',
            'dreicor.com' => 'Dreicor, Inc.',
            'goodgriefnwo.org' => 'Good Grief of Northwest Ohio',
            'hpwohio.org' => 'Health Partners of Western Ohio',
            'legacy.rcolaw.com' => "Robison, Curphey & O'Connell, LLC",
            'ottawahills.org' => 'Village of Ottawa Hills',
            'toledodesigncollective.org' => 'Toledo Design Collective',
            'toledodiocese.org' => 'Catholic Diocese of Toledo',
            'treca.org' => 'TRECA Digital Academy',
        ],
    ];

    public function handle(LinodeClient $linode): int
    {
        $added = 0;
        foreach ($linode->accounts() as $account) {
            foreach ($linode->invoices($account) as $invoice) {
                if ($invoice['date'] < $this->option('since')) {
                    continue;
                }
                foreach ($linode->items($account, $invoice['id']) as $line) {
                    [$id, $label] = LinodeBillSplit::server($line['label']);
                    $server = HostingServer::firstOrCreate(['account' => $account, 'linode_id' => $id], ['label' => $label]);
                    $added += (int) $server->wasRecentlyCreated;
                    $server->billedOn($invoice['date']);
                }
            }
        }
        $this->line("{$added} servers added.");

        if ($this->option('seed')) {
            $this->seed();
        }

        $waiting = HostingServer::with('sites')->get()->reject->isAssigned();
        foreach ($waiting as $server) {
            $this->warn("Unassigned: {$server->label} ({$server->account} {$server->linode_id})");
        }

        return self::SUCCESS;
    }

    private function seed(): void
    {
        $companies = Company::pluck('id', 'name');
        $id = function (?string $name) use ($companies) {
            if ($name !== null && ! isset($companies[$name])) {
                $this->error("No client named {$name}: left unassigned.");
            }

            return $name === null ? null : ($companies[$name] ?? false);
        };

        foreach (HostingServer::all() as $server) {
            if ($server->isAssigned()) {
                continue;
            }
            $for = self::SERVERS[$server->account][$server->label] ?? self::SERVERS[$server->account]['*'] ?? null;
            if ($for === self::SHARED) {
                foreach (self::SITES[$server->label] ?? [] as $site => $client) {
                    if (($company = $id($client)) !== false) {
                        $server->sites()->create(['name' => $site, 'company_id' => $company]);
                    }
                }
                $server->update(['shared' => true]);
            } elseif ($for === self::NOT_BILLED) {
                $server->update(['not_billed' => true]);
            } elseif (is_string($for) && ($company = $id($for)) !== false) {
                $server->update(['company_id' => $company]);
            }
        }
    }
}
