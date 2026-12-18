<?php

namespace Tests\Feature;

use App\Jobs\SendClientUpdateJob;
use App\Mail\ClientUpdateEmail;
use App\Models\ClientUpdate;
use App\Models\Company;
use App\Models\Contact;
use App\Models\HostingServer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mailer\Bridge\Postmark\Transport\MessageStreamHeader;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

// Client updates: one message about the servers emailed to the hosting
// contacts picked, each their own email, with a way to unsubscribe.
class ClientUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Contact $rosa;

    private Contact $priya;

    private Contact $tomas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['name' => 'Bill Sattler', 'email' => 'bill@studio.test']);
        $alder = Company::create(['name' => 'Alder & Finch Design']);
        $marsh = Company::create(['name' => 'Marsh Grove Bakery']);
        $this->rosa = $alder->contacts()->create(['name' => 'Rosa Alder', 'email' => 'rosa@alderfinch.co', 'is_hosting' => true]);
        $this->priya = $alder->contacts()->create(['name' => 'Priya Sen', 'email' => 'priya@alderfinch.co', 'is_billing' => true]);
        $this->tomas = $marsh->contacts()->create(['name' => 'Tomas Marsh', 'email' => 'tomas@marshgrove.co', 'is_hosting' => true]);
    }

    private function draft(array $fields = []): ClientUpdate
    {
        $id = $this->actingAs($this->admin)->postJson('/api/client-updates')->assertOk()->json('id');
        $this->actingAs($this->admin)->patchJson("/api/client-updates/{$id}", [
            'subject' => 'Patches applied to your server',
            'body' => '<p>Hi :first_name,</p><p>We patched the servers for :company.<script>alert(1)</script></p>',
            'contact_ids' => [$this->rosa->id, $this->tomas->id],
            ...$fields,
        ])->assertOk();

        return ClientUpdate::findOrFail($id);
    }

    public function test_a_new_update_starts_with_the_default_message_which_can_be_changed(): void
    {
        $body = $this->actingAs($this->admin)->postJson('/api/client-updates')->assertOk()->json('body');
        $this->assertStringContainsString('we have applied a security patch', $body);
        $this->assertStringContainsString('Bill Sattler<br>Madhouse Studio', $body);

        $this->actingAs($this->admin)->putJson('/api/client-updates/default-message', ['body' => '<p></p>'])->assertUnprocessable();
        $this->actingAs($this->admin)->putJson('/api/client-updates/default-message', ['body' => '<p>Scheduled maintenance tonight.</p>'])->assertOk();

        $this->actingAs($this->admin)->postJson('/api/client-updates')->assertOk()->assertJsonPath('body', '<p>Scheduled maintenance tonight.</p>');
    }

    public function test_only_people_with_the_permission_use_it(): void
    {
        $member = User::factory()->teamMember()->create();
        $this->actingAs($member)->get('/client-updates')->assertForbidden();
        $this->actingAs($member)->postJson('/api/client-updates')->assertForbidden();

        $member->forceFill(['permissions' => ['client_updates']])->save();
        $this->actingAs($member->fresh())->get('/client-updates')->assertOk();
    }

    public function test_the_page_lists_hosting_contacts_by_client_and_who_has_hosting_but_no_contact(): void
    {
        $update = $this->draft();
        $hosted = Company::create(['name' => 'Cedar Point Dental']);
        HostingServer::create(['account' => 'studio', 'linode_id' => 1, 'label' => 'server-a', 'company_id' => $hosted->id]);

        $this->actingAs($this->admin)->get("/client-updates/{$update->id}")->assertInertia(fn ($page) => $page
            ->component('ClientUpdates/Show')
            ->where('audience.companies.0.name', 'Alder & Finch Design')
            ->where('audience.companies.0.contacts', fn ($contacts) => collect($contacts)->pluck('name')->all() === ['Rosa Alder'])
            ->where('audience.missing.0.name', 'Cedar Point Dental')
            ->where('audience.servers.0.label', 'server-a'));
    }

    public function test_the_preview_fills_in_the_first_contact_and_keeps_only_safe_html(): void
    {
        $html = $this->actingAs($this->admin)->postJson('/api/client-updates/preview', [
            'subject' => 'Patches',
            'body' => '<p>Hi :first_name,</p><p>For :company.<script>alert(1)</script></p>',
            'contact_ids' => [$this->rosa->id],
        ])->assertOk()->json('html');

        $this->assertStringContainsString('Hi Rosa,', $html);
        $this->assertStringContainsString('For Alder &amp; Finch Design.', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('Unsubscribe from further updates.', $html);
    }

    public function test_a_test_goes_only_to_you(): void
    {
        Mail::fake();
        $update = $this->draft();

        $this->actingAs($this->admin)->postJson("/api/client-updates/{$update->id}/test")->assertOk()->assertJsonPath('sent_to', 'bill@studio.test');

        Mail::assertSent(ClientUpdateEmail::class, fn (ClientUpdateEmail $mail) => $mail->hasTo('bill@studio.test') && $mail->unsubscribeUrl === null);
        Mail::assertSentCount(1);
        $this->assertTrue($update->fresh()->isDraft());
    }

    public function test_sending_emails_each_hosting_contact_picked_once(): void
    {
        $update = $this->draft(['contact_ids' => [$this->rosa->id, $this->tomas->id, $this->priya->id]]);

        // Priya isn't a hosting contact, so it goes to two, not three.
        $this->actingAs($this->admin)->postJson("/api/client-updates/{$update->id}/send", ['count' => 3])
            ->assertUnprocessable()->assertJsonPath('message', 'It would now go to 2 contacts, not 3. Check the list and send again.');

        $this->actingAs($this->admin)->postJson("/api/client-updates/{$update->id}/send", ['count' => 2])
            ->assertOk()->assertJsonPath('status', 'sent')->assertJsonPath('sent_by', 'Bill Sattler');

        $update->refresh();
        $this->assertSame(['sent', 'sent'], $update->recipients->pluck('status')->all(), (string) $update->recipients->pluck('error')->implode(' | '));
        $this->assertSame(['rosa@alderfinch.co', 'tomas@marshgrove.co'], $update->recipients->pluck('email')->all());

        // Never twice, and no more editing.
        $this->actingAs($this->admin)->postJson("/api/client-updates/{$update->id}/send", ['count' => 2])->assertUnprocessable();
        $this->actingAs($this->admin)->patchJson("/api/client-updates/{$update->id}", ['subject' => 'Changed'])->assertUnprocessable();
        $this->actingAs($this->admin)->deleteJson("/api/client-updates/{$update->id}")->assertUnprocessable();
        $this->assertSame(2, $update->recipients()->count());
    }

    public function test_each_email_is_personal_and_carries_its_unsubscribe_link(): void
    {
        Mail::fake();
        $update = $this->draft();
        $this->actingAs($this->admin)->postJson("/api/client-updates/{$update->id}/send", ['count' => 2])->assertOk();

        Mail::assertSentCount(2);
        Mail::assertSent(ClientUpdateEmail::class, function (ClientUpdateEmail $mail) {
            if (! $mail->hasTo('rosa@alderfinch.co')) {
                return false;
            }
            $html = $mail->render();

            return str_contains($html, 'Hi Rosa,')
                && str_contains($html, $mail->unsubscribeUrl)
                && str_contains($mail->unsubscribeUrl, "/updates/unsubscribe/{$this->rosa->id}")
                && $mail->headers()->text['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click';
        });
    }

    public function test_it_goes_on_the_broadcast_stream_when_one_is_set(): void
    {
        config(['services.postmark.broadcast_stream' => 'broadcast']);
        $mail = new ClientUpdateEmail('Patches', '<p>Hi</p>', 'Rosa Alder', 'Alder & Finch Design', 'https://example.test/u');
        $message = new Email;
        $mail->build();
        foreach ((fn () => $this->callbacks)->call($mail) as $callback) {
            $callback($message);
        }

        $this->assertInstanceOf(MessageStreamHeader::class, $message->getHeaders()->get('X-PM-Message-Stream'));
    }

    public function test_the_unsubscribe_link_asks_first_then_stops_further_updates(): void
    {
        $url = URL::signedRoute('client-updates.unsubscribe', ['contact' => $this->rosa->id]);

        // Opening it (as a mail scanner does) changes nothing.
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('Public/UpdatesUnsubscribe')->where('done', false));
        $this->assertNull($this->rosa->fresh()->updates_unsubscribed_at);

        // Unsigned or tampered: refused.
        $this->post("/updates/unsubscribe/{$this->tomas->id}")->assertForbidden();

        // The button, or a mail app's one-click button (no CSRF token).
        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->assertNotNull($this->rosa->fresh()->updates_unsubscribed_at);

        // Left out of the next one, even if picked.
        $update = $this->draft();
        $this->actingAs($this->admin)->postJson("/api/client-updates/{$update->id}/send", ['count' => 1])->assertOk();
        $this->assertSame(['tomas@marshgrove.co'], $update->recipients()->pluck('email')->all());
    }

    public function test_someone_who_unsubscribes_after_the_send_starts_is_skipped(): void
    {
        $update = $this->draft();
        Contact::whereKey($this->rosa->id)->update(['updates_unsubscribed_at' => now()]);
        $update->update(['status' => ClientUpdate::SENT]);
        $recipient = $update->recipients()->create(['contact_id' => $this->rosa->id, 'name' => 'Rosa Alder', 'email' => 'rosa@alderfinch.co']);

        Mail::fake();
        dispatch(new SendClientUpdateJob($recipient->id));

        Mail::assertNothingSent();
        $this->assertSame('skipped', $recipient->fresh()->status);
    }

    public function test_the_team_can_resubscribe_a_contact_who_asks(): void
    {
        Contact::whereKey($this->rosa->id)->update(['updates_unsubscribed_at' => now()]);

        $this->actingAs($this->admin)->patchJson("/api/contacts/{$this->rosa->id}", ['resubscribe' => true])
            ->assertOk()->assertJsonPath('updates_unsubscribed_at', null)->assertJsonPath('is_hosting', true);
    }
}
