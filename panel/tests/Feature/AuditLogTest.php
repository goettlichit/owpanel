<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Site;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_the_audit_log(): void
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        Audit::record('auth.login', user: $admin);

        $this->actingAs($admin)
            ->get('/audit-log')
            ->assertOk()
            ->assertSee('bg-green-lt">Angemeldet</span>', false)
            // The key only as the value of the action list, never as text.
            ->assertDontSee('>auth.login<', false)
            ->assertSee('<option value="auth.login"', false)
            ->assertSee($admin->name);
    }

    public function test_customer_cannot_see_the_audit_log(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/audit-log')
            ->assertForbidden();
    }

    public function test_customer_does_not_see_the_audit_log_in_the_navigation(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertDontSee('/audit-log');
    }

    public function test_guest_cannot_see_the_audit_log(): void
    {
        $this->get('/audit-log')->assertRedirect('/login');
    }

    public function test_entries_cannot_be_changed(): void
    {
        $entry = Audit::record('auth.login');

        $this->expectException(LogicException::class);
        $entry->update(['action' => 'something.else']);
    }

    public function test_entries_survive_when_the_user_is_deleted(): void
    {
        $user = User::factory()->create();
        Audit::record('auth.login', user: $user);

        $user->delete();

        $entry = AuditLog::sole();
        $this->assertSame($user->id, $entry->user_id);
        $this->assertNull($entry->user);
    }

    public function test_each_entry_opens_with_all_its_details(): void
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        $site = Site::factory()->create(['domain' => 'audit.example.de']);
        $entry = Audit::record('site.dns_record_set', $site, ['host' => 'audit.example.de', 'type' => 'A', 'old' => '198.51.100.7', 'new' => '203.0.113.10', 'ttl' => 300], $admin);

        $this->actingAs($admin)->get(route('audit-log.index'))->assertOk()->assertSee(route('audit-log.show', $entry));
        $this->actingAs($admin)->get(route('audit-log.show', $entry))->assertOk()
            ->assertSee('site.dns_record_set')->assertSee('198.51.100.7')->assertSee('203.0.113.10')
            ->assertSee(route('sites.show', $site))->assertSee($admin->email);
        $this->actingAs($admin)->get('/audit-log/01JUNKNOWNENTRY0000000000')->assertNotFound();
    }

    public function test_entries_of_deleted_objects_have_no_link_and_customers_see_nothing(): void
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        $entry = Audit::record('site.deleted', null, ['domain' => 'gone.example.de'], $admin);
        DB::table('audit_logs')->where('id', $entry->id)->update(['subject_type' => 'Site', 'subject_id' => '01JGONE0000000000000000000']);

        $this->actingAs($admin)->get(route('audit-log.show', $entry))->assertOk()
            ->assertSee('gone.example.de')->assertDontSee(__('audit.show.open_subject'));

        $customer = User::factory()->create(['customer_id' => Customer::factory()->create()->id]);
        $this->actingAs($customer)->get(route('audit-log.show', $entry))->assertForbidden();
    }

    public function test_the_log_can_be_searched_by_text_action_and_day(): void
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        $dns = Audit::record('site.dns_record_deleted', null, ['host' => 'search.example.de', 'type' => 'A', 'value' => '203.0.113.10'], $admin);
        $other = Audit::record('site.dns_record_set', null, ['host' => 'other.example.de', 'type' => 'A', 'old' => '', 'new' => '203.0.113.11', 'ttl' => 300], $admin);
        $login = Audit::record('auth.login', user: $admin);
        DB::table('audit_logs')->where('id', $login->id)->update(['created_at' => '2026-01-15 10:00:00']);
        $show = fn (AuditLog $entry) => route('audit-log.show', $entry);

        // Folded away without a search, open with one.
        $this->actingAs($admin)->get('/audit-log')->assertOk()
            ->assertSee('class="collapse" id="audit-search"', false);
        // A text in the details.
        $this->actingAs($admin)->get('/audit-log?q=search.example')->assertOk()
            ->assertSee('class="collapse show" id="audit-search"', false)
            ->assertSee($show($dns))->assertDontSee($show($other))->assertDontSee($show($login))
            ->assertSee('1 Treffer');
        // The user's first or last name (users has no column "name").
        $searchable = User::factory()->admin()->create(['first_name' => 'Wilhelmina', 'last_name' => 'Searchable']);
        $byOther = Audit::record('auth.login', user: $searchable);
        $this->actingAs($admin)->get('/audit-log?q=Searchabl')->assertOk()
            ->assertSee($show($byOther))->assertDontSee($show($dns));
        $this->actingAs($admin)->get('/audit-log?q=Wilhelm')->assertOk()->assertSee($show($byOther));
        // A part of the label, case does not matter.
        $this->actingAs($admin)->get('/audit-log?q=dns-eintrag')->assertOk()
            ->assertSee($show($dns))->assertSee($show($other))->assertDontSee($show($login));
        // The action list.
        $this->actingAs($admin)->get('/audit-log?action=site.dns_record_set')->assertOk()
            ->assertSee($show($other))->assertDontSee($show($dns))
            ->assertSee('value="site.dns_record_deleted"', false);
        // A day in the display time zone.
        $this->actingAs($admin)->get('/audit-log?day=2026-01-15')->assertOk()
            ->assertSee($show($login))->assertDontSee($show($dns));
        // Nothing found, and wrong input.
        $this->actingAs($admin)->get('/audit-log?q=nothing-like-this')->assertOk()->assertSee('Keine Einträge zu dieser Suche.');
        $this->actingAs($admin)->get('/audit-log?day=15.01.2026')->assertSessionHasErrors('day');
    }
}
