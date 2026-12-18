<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_one_contact_per_company_can_be_primary(): void
    {
        $user = User::factory()->create();
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $first = $company->contacts()->create(['name' => 'Rosa Alder', 'is_primary' => true]);

        $this->actingAs($user)->postJson("/api/companies/{$company->id}/contacts", [
            'name' => 'Priya Sen',
            'is_primary' => true,
        ])->assertCreated();

        $this->assertFalse($first->fresh()->is_primary);
    }

    public function test_a_company_can_have_several_billing_contacts(): void
    {
        $user = User::factory()->create();
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $first = $company->contacts()->create(['name' => 'Rosa Alder', 'is_billing' => true]);
        $second = $company->contacts()->create(['name' => 'Priya Sen']);

        $this->actingAs($user)->patchJson("/api/contacts/{$second->id}", [
            'is_billing' => true,
        ])->assertOk();

        $this->assertTrue($first->fresh()->is_billing);
        $this->assertTrue($second->fresh()->is_billing);
    }

    public function test_primary_and_billing_flags_are_independent_per_company(): void
    {
        $user = User::factory()->create();
        $companyA = Company::create(['name' => 'Alder & Finch Design']);
        $companyB = Company::create(['name' => 'Marsh Grove Bakery']);
        $companyA->contacts()->create(['name' => 'Rosa Alder', 'is_primary' => true]);
        $contactB = $companyB->contacts()->create(['name' => 'Tomas Marsh']);

        $this->actingAs($user)->patchJson("/api/contacts/{$contactB->id}", [
            'is_primary' => true,
        ])->assertOk();

        $this->assertTrue($companyA->contacts()->first()->is_primary);
        $this->assertTrue($contactB->fresh()->is_primary);
    }

    // Hosting sits on top of primary and billing, any number per client,
    // and is off unless set (a client can have none).
    public function test_hosting_contacts_sit_on_top_of_primary_and_billing(): void
    {
        $user = User::factory()->create();
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $rosa = $company->contacts()->create(['name' => 'Rosa Alder', 'is_primary' => true, 'is_billing' => true]);

        $priya = $this->actingAs($user)->postJson("/api/companies/{$company->id}/contacts", ['name' => 'Priya Sen'])
            ->assertCreated()->assertJsonPath('is_hosting', false)->json('id');

        $this->actingAs($user)->patchJson("/api/contacts/{$rosa->id}", ['is_hosting' => true])->assertOk()
            ->assertJsonPath('is_primary', true)->assertJsonPath('is_billing', true)->assertJsonPath('is_hosting', true);
        $this->actingAs($user)->patchJson("/api/contacts/{$priya}", ['is_hosting' => true])->assertOk();

        $this->assertSame(2, $company->contacts()->where('is_hosting', true)->count());

        $this->actingAs($user)->patchJson("/api/contacts/{$rosa->id}", ['is_hosting' => false])->assertOk()
            ->assertJsonPath('is_primary', true)->assertJsonPath('is_billing', true);
        $this->assertFalse($rosa->fresh()->is_hosting);
        $this->assertTrue(Company::create(['name' => 'Marsh Grove Bakery'])->contacts()->where('is_hosting', true)->doesntExist());
    }

    // What the Edit contact drawer sends: every field at once.
    public function test_a_contacts_details_can_be_edited(): void
    {
        $user = User::factory()->create();
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $contact = $company->contacts()->create(['name' => 'Rosa Alder', 'email' => 'rosa@example.com']);

        $this->actingAs($user)->patchJson("/api/contacts/{$contact->id}", [
            'name' => 'Rosa Alder-Finch',
            'role' => 'Creative Director',
            'email' => 'rosa@alderfinch.com',
            'phone' => '419-555-0100',
            'is_primary' => true,
            'is_billing' => false,
        ])->assertOk();

        $contact->refresh();
        $this->assertSame('Rosa Alder-Finch', $contact->name);
        $this->assertSame('Creative Director', $contact->role);
        $this->assertSame('rosa@alderfinch.com', $contact->email);
        $this->assertSame('419-555-0100', $contact->phone);
        $this->assertTrue($contact->is_primary);
    }

    public function test_editing_a_contact_rejects_an_invalid_email(): void
    {
        $user = User::factory()->create();
        $company = Company::create(['name' => 'Alder & Finch Design']);
        $contact = $company->contacts()->create(['name' => 'Rosa Alder']);

        $this->actingAs($user)->patchJson("/api/contacts/{$contact->id}", [
            'email' => 'not-an-email',
        ])->assertUnprocessable();
    }
}
