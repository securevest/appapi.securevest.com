<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\Admin;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupportTicketsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $aliases = app('router')->getMiddleware();
        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            $aliases['balance.integrity'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));
    }

    private function customer(): User
    {
        $suffix = Str::lower(Str::random(6));

        $user = User::create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'username' => 'ada' . $suffix,
            'email' => "ada{$suffix}@example.com",
            'phone_number' => '0803' . random_int(1000000, 9999999),
            'password' => 'Password12345',
        ]);

        $user->forceFill(['status' => 'active', 'tier' => 1])->save();

        return $user->fresh();
    }

    private function admin(string $role): Admin
    {
        return Admin::create([
            'name' => 'Tola ' . $role,
            'email' => $role . Str::lower(Str::random(4)) . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ])->fresh();
    }

    private function openTicket(User $user, array $overrides = []): string
    {
        Sanctum::actingAs($user);

        return $this->postJson('/api/support/tickets', array_merge([
            'category' => 'transaction',
            'subject' => 'Transfer not received',
            'message' => 'I sent money yesterday and it has not arrived.',
            'transaction_reference' => 'SV123456',
        ], $overrides))->assertCreated()->json('ticket.reference');
    }

    public function test_contacts_start_with_the_defaults(): void
    {
        Sanctum::actingAs($this->customer());

        $this->getJson('/api/support/contacts')
            ->assertOk()
            ->assertJsonPath('email', 'support@securevests.com')
            ->assertJsonPath('phone', '08168208565')
            ->assertJsonPath('whatsapp', '08038232080')
            ->assertJsonPath('whatsapp_link', 'https://wa.me/2348038232080')
            ->assertJsonPath('hours', '24hrs')
            ->assertJsonFragment(['key' => 'transaction']);
    }

    public function test_super_admin_changes_contacts_and_the_app_sees_them(): void
    {
        Sanctum::actingAs($this->admin('super_admin'));

        $this->putJson('/api/admin/support-settings', [
            'phone' => '08011112222',
            'whatsapp' => '',
            'hours' => 'Mon to Sat, 8am to 8pm',
        ])->assertOk()->assertJsonPath('contacts.phone', '08011112222');

        Sanctum::actingAs($this->customer());
        $this->getJson('/api/support/contacts')
            ->assertOk()
            ->assertJsonPath('phone', '08011112222')
            ->assertJsonPath('whatsapp', null)
            ->assertJsonPath('whatsapp_link', null)
            ->assertJsonPath('hours', 'Mon to Sat, 8am to 8pm')
            ->assertJsonPath('email', 'support@securevests.com');
    }

    public function test_contact_rules(): void
    {
        Sanctum::actingAs($this->admin('super_admin'));

        $this->putJson('/api/admin/support-settings', ['phone' => '12345'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->putJson('/api/admin/support-settings', ['email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->putJson('/api/admin/support-settings', ['email' => '', 'phone' => '', 'whatsapp' => ''])->assertStatus(422);

        // Support can see the contacts but not change them.
        Sanctum::actingAs($this->admin('support'));
        $this->getJson('/api/admin/support-settings')->assertOk();
        $this->putJson('/api/admin/support-settings', ['hours' => '9 to 5'])->assertForbidden();
    }

    public function test_customer_opens_a_ticket_and_sees_it(): void
    {
        $user = $this->customer();
        $reference = $this->openTicket($user);

        $this->assertMatchesRegularExpression('/^SVT-[A-Z0-9]{6}$/', $reference);

        $this->getJson('/api/support/tickets')->assertOk()->assertJsonPath('tickets.data.0.reference', $reference);

        $this->getJson("/api/support/tickets/{$reference}")
            ->assertOk()
            ->assertJsonPath('ticket.status', 'open')
            ->assertJsonPath('ticket.messages.0.from', 'customer')
            ->assertJsonCount(1, 'ticket.messages');
    }

    public function test_bad_category_is_refused(): void
    {
        Sanctum::actingAs($this->customer());

        $this->postJson('/api/support/tickets', [
            'category' => 'nonsense',
            'subject' => 'Hello there',
            'message' => 'This is a long enough message.',
        ])->assertStatus(422)->assertJsonValidationErrors('category');
    }

    public function test_open_ticket_limit(): void
    {
        config(['support.max_open_tickets' => 2]);
        $user = $this->customer();

        $this->openTicket($user);
        $this->openTicket($user);

        $this->postJson('/api/support/tickets', [
            'category' => 'other',
            'subject' => 'Third one',
            'message' => 'This is a long enough message.',
        ])->assertStatus(422)->assertJsonValidationErrors('message');
    }

    public function test_customer_cannot_see_someone_elses_ticket(): void
    {
        $reference = $this->openTicket($this->customer());

        Sanctum::actingAs($this->customer());
        $this->getJson("/api/support/tickets/{$reference}")->assertNotFound();
        $this->postJson("/api/support/tickets/{$reference}/reply", ['message' => 'Hi'])->assertNotFound();
    }

    public function test_support_replies_and_customer_is_notified(): void
    {
        $user = $this->customer();
        $reference = $this->openTicket($user);
        $ticket = SupportTicket::where('reference', $reference)->firstOrFail();

        $admin = $this->admin('support');
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/support-tickets')->assertOk()->assertJsonPath('tickets.data.0.reference', $reference);
        $this->getJson('/api/admin/support-tickets/summary')->assertOk()->assertJsonPath('waiting', 1);

        $this->postJson("/api/admin/support-tickets/{$ticket->id}/reply", ['message' => 'We are checking with the bank.'])
            ->assertOk()
            ->assertJsonPath('ticket.status', 'answered');

        $this->assertSame($admin->id, $ticket->fresh()->assigned_admin_id);
        $this->assertTrue(UserNotification::where('user_id', $user->id)->where('title', 'Support replied')->exists());

        // The customer sees the reply without admin ids or emails.
        Sanctum::actingAs($user);
        $msg = $this->getJson("/api/support/tickets/{$reference}")->assertOk()->json('ticket.messages.1');
        $this->assertSame('admin', $msg['from']);
        $this->assertSame('Tola (SecureVest Support)', $msg['name']);
        $this->assertArrayNotHasKey('author_id', $msg);
    }

    public function test_customer_reply_reopens_a_resolved_ticket(): void
    {
        $user = $this->customer();
        $reference = $this->openTicket($user);
        $ticket = SupportTicket::where('reference', $reference)->firstOrFail();

        Sanctum::actingAs($this->admin('support'));
        $this->postJson("/api/admin/support-tickets/{$ticket->id}/reply", ['message' => 'Fixed.', 'resolve' => true])
            ->assertOk()
            ->assertJsonPath('ticket.status', 'resolved');

        Sanctum::actingAs($user);
        $this->postJson("/api/support/tickets/{$reference}/reply", ['message' => 'Still not there'])
            ->assertOk()
            ->assertJsonPath('ticket.status', 'open');
    }

    public function test_closed_ticket_takes_no_replies(): void
    {
        $user = $this->customer();
        $reference = $this->openTicket($user);

        $this->postJson("/api/support/tickets/{$reference}/close")->assertOk()->assertJsonPath('ticket.status', 'closed');
        $this->postJson("/api/support/tickets/{$reference}/reply", ['message' => 'Hello'])->assertStatus(422);
    }

    public function test_roles(): void
    {
        $reference = $this->openTicket($this->customer());
        $ticket = SupportTicket::where('reference', $reference)->firstOrFail();

        // Compliance can read but not reply.
        Sanctum::actingAs($this->admin('compliance'));
        $this->getJson("/api/admin/support-tickets/{$ticket->id}")->assertOk();
        $this->postJson("/api/admin/support-tickets/{$ticket->id}/reply", ['message' => 'Hi'])->assertForbidden();

        // Finance can't see complaints.
        Sanctum::actingAs($this->admin('finance'));
        $this->getJson('/api/admin/support-tickets')->assertForbidden();
    }
}
