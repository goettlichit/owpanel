<?php

namespace Tests\Feature;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Models\Customer;
use App\Models\Server;
use App\Models\ServerTask;
use App\Models\Site;
use App\Models\User;
use App\Servers\ScriptCall;
use App\Servers\ScriptRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\Fakes\FakeScriptRunner;
use Tests\TestCase;

/**
 * Static websites (E-254): chosen on creation, switched both ways by
 * administrators and the customer of the website.
 */
class SiteTypeTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->withTwoFactor()->create();
    }

    public function test_a_new_static_website_has_no_php(): void
    {
        $runner = new FakeScriptRunner([
            '{"ok":true,"script":"site-create","domain":"static.example.de","user":"ow38217","uid":38217,"type":"static","php":null,"https":false}'."\n",
        ]);
        $this->app->instance(ScriptRunner::class, $runner);
        Server::factory()->create(['php_versions' => ['8.5']]);
        $admin = $this->admin();

        $this->actingAs($admin)->get('/sites/create')->assertOk()->assertSee(__('sites.form.type_static'));
        // A PHP version sent along is ignored for a static website.
        $this->actingAs($admin)->post('/sites', ['domain' => 'static.example.de', 'type' => 'static', 'php' => '8.5'])->assertRedirect();

        $task = ServerTask::where('script', ServerScript::SiteCreate->value)->sole();
        $this->assertSame(['--domain', 'static.example.de', '--type', 'static'], array_slice($task->arguments, 0, 4));
        $this->assertNotContains('--php', $task->arguments);
        $site = Site::sole();
        $this->assertSame(Site::TYPE_STATIC, $site->type);
        $this->assertNull($site->php_version);

        // Type on "Website"; no menu entry PHP, its page leads to "Website".
        $this->actingAs($admin)->get("/sites/{$site->id}/website")->assertOk()
            ->assertSee(__('sites.type.title'))->assertDontSee(route('sites.php.show', $site), false);
        $this->actingAs($admin)->get("/sites/{$site->id}/php")->assertRedirect(route('sites.website.show', $site));
        $this->actingAs($admin)->get('/sites')->assertOk()->assertSee(__('sites.type.static'));
        $this->actingAs($admin)->post('/sites', ['domain' => 'other.example.de', 'type' => 'node'])->assertSessionHasErrors('type');
    }

    public function test_a_php_website_becomes_static_and_back(): void
    {
        Queue::fake();
        $server = Server::factory()->create(['php_versions' => ['8.5', '8.6']]);
        $site = Site::factory()->for($server)->create(['domain' => 'shop.example.de', 'system_user' => 'ow38217', 'php_version' => '8.5']);
        $site->cronJobs()->create(['schedule' => '*/5 * * * *', 'command' => 'echo hi', 'enabled' => true]);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/sites/{$site->id}/type", ['type' => 'static'])->assertRedirect();
        $create = ServerTask::where('script', ServerScript::SiteCreate->value)->sole();
        $this->assertSame(['--domain', 'shop.example.de', '--type', 'static', '--user', 'ow38217'], array_slice($create->arguments, 0, 6));
        $this->assertNotContains('--php', $create->arguments);
        $this->assertSame(1, ServerTask::where('script', ServerScript::SiteCron->value)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'site.type_changed']);
        // The type changes with the answer of the server.
        $this->assertSame(Site::TYPE_PHP, $site->fresh()->type);
        $create->forceFill(['status' => TaskStatus::Succeeded, 'result' => ['ok' => true, 'type' => 'static', 'php' => null]])->save();
        $site->fresh()->taskFinished($create);
        $site->refresh();
        $this->assertSame(Site::TYPE_STATIC, $site->type);
        $this->assertNull($site->php_version);

        // No PHP version or settings for a static website.
        ServerTask::query()->delete();
        $this->actingAs($admin)->post("/sites/{$site->id}/php", ['php' => '8.6'])->assertSessionHas('error', __('sites.type.no_php'));
        $this->assertSame(0, ServerTask::count());

        // Back to PHP, in the chosen version.
        $this->actingAs($admin)->post("/sites/{$site->id}/type", ['type' => 'php', 'php' => '8.6'])->assertRedirect();
        $back = ServerTask::where('script', ServerScript::SiteCreate->value)->sole();
        $this->assertSame(['--type', 'php'], array_slice($back->arguments, 2, 2));
        $this->assertSame(['--php', '8.6'], array_slice($back->arguments, array_search('--php', $back->arguments, true), 2));
        $back->forceFill(['status' => TaskStatus::Succeeded, 'result' => ['ok' => true, 'type' => 'php', 'php' => '8.6']])->save();
        $site->fresh()->taskFinished($back);
        $this->assertSame(['php', '8.6'], [$site->fresh()->type, $site->fresh()->php_version]);
    }

    public function test_the_switch_refuses_busy_websites_missing_versions_and_no_change(): void
    {
        Queue::fake();
        $server = Server::factory()->create(['php_versions' => ['8.5']]);
        $site = Site::factory()->for($server)->create(['php_version' => '8.5']);
        $admin = $this->admin();

        $this->actingAs($admin)->post("/sites/{$site->id}/type", ['type' => 'php'])->assertRedirect();
        $this->actingAs($admin)->post("/sites/{$site->id}/type", ['type' => 'node'])->assertSessionHasErrors('type');
        $this->assertSame(0, ServerTask::count());

        $site->forceFill(['type' => Site::TYPE_STATIC, 'php_version' => null])->save();
        $this->actingAs($admin)->post("/sites/{$site->id}/type", ['type' => 'php', 'php' => '8.6'])
            ->assertSessionHas('error', __('sites.php.not_installed', ['version' => '8.6']));
        ServerTask::factory()->create(['server_id' => $server->id, 'site_id' => $site->id, 'status' => TaskStatus::Running->value]);
        $this->actingAs($admin)->post("/sites/{$site->id}/type", ['type' => 'php'])->assertSessionHas('error', __('sites.php.busy'));
        $this->assertSame(1, ServerTask::count());
    }

    public function test_customers_switch_only_their_own_websites(): void
    {
        Queue::fake();
        $server = Server::factory()->create(['php_versions' => ['8.5']]);
        $customer = Customer::factory()->create();
        $user = User::factory()->create(['customer_id' => $customer->id, 'password_change_required' => false]);
        $own = Site::factory()->for($customer)->for($server)->create(['php_version' => '8.5']);
        $foreign = Site::factory()->for(Customer::factory())->for($server)->create(['php_version' => '8.5']);

        $this->actingAs($user)->post("/my/sites/{$foreign->id}/type", ['type' => 'static'])->assertForbidden();
        $this->actingAs($user)->post("/sites/{$own->id}/type", ['type' => 'static'])->assertForbidden();
        $this->assertSame(0, ServerTask::count());

        $this->actingAs($user)->get("/my/sites/{$own->id}/website")->assertOk()->assertSee(__('sites.type.title'))
            ->assertDontSee(__('sites.customer.title'))->assertSee(route('my.sites.php.show', $own), false);
        $this->actingAs($user)->get("/my/sites/{$foreign->id}/website")->assertForbidden();
        $this->actingAs($user)->post("/my/sites/{$own->id}/type", ['type' => 'static'])->assertRedirect();
        $this->assertSame(['--type', 'static'], array_slice(ServerTask::where('script', ServerScript::SiteCreate->value)->sole()->arguments, 2, 2));
    }

    public function test_the_script_call_accepts_only_known_types(): void
    {
        $this->assertSame(['--domain', 'a.example.de', '--type', 'static', '--user', 'ow38217'],
            ScriptCall::siteCreate('a.example.de', 'ow38217', false, php: '8.5', type: 'static')->arguments);
        $this->expectException(InvalidArgumentException::class);
        ScriptCall::siteCreate('a.example.de', 'ow38217', false, type: 'node');
    }
}
