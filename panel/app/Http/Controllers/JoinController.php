<?php

namespace App\Http\Controllers;

use App\Backups\BackupTarget;
use App\Models\Server;
use App\Models\ServerJoinToken;
use App\Models\ServerTask;
use App\Servers\HostKey;
use App\Servers\ScriptCall;
use App\Servers\ScriptsArchive;
use App\Support\Audit;
use App\Support\PanelRelease;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * What a new server asks for while it joins (E-166, E-196): only with an
 * open one-time code in the Authorization header. A wrong, used or expired
 * code gets the same 404 as an unknown page. Answers are plain key=value
 * lines, so the installer reads them without extra tools.
 */
class JoinController extends Controller
{
    public function info(Request $request): Response
    {
        $token = $this->token($request);
        $key = $this->panelKey();
        abort_if($key === null || ! ScriptsArchive::available(), 503);

        return $this->lines([
            'version' => PanelRelease::installed(),
            'name' => $token->name,
            // "observed" sets up only the agent (E-215).
            'mode' => $token->observed() ? 'observed' : 'web',
            'timezone' => (string) config('owpanel.timezone'),
            'ssh_key' => $key,
            'sha256' => hash_file('sha256', ScriptsArchive::path()),
            'signed' => ScriptsArchive::signature() !== null ? '1' : '0',
        ]);
    }

    public function archive(Request $request): BinaryFileResponse
    {
        $this->token($request);
        abort_unless(ScriptsArchive::available(), 503);

        return response()->download(ScriptsArchive::path(), basename(ScriptsArchive::path()), ['Content-Type' => 'application/gzip']);
    }

    public function signature(Request $request): Response
    {
        $this->token($request);
        $signature = ScriptsArchive::signature();
        abort_if($signature === null, 404);

        return response($signature, 200, ['Content-Type' => 'text/plain']);
    }

    /**
     * The server says who it is. The panel pins its host key, uses up the
     * code and confirms the firewall over the private address at once; a
     * server the panel cannot reach rolls its firewall back by itself. An
     * observed server (E-215) has no firewall and no backend: the panel
     * reads its updates over SSH instead, which the installer waits for.
     */
    public function register(Request $request): Response
    {
        $token = $this->token($request);
        $validator = Validator::make($request->only(['hostname', 'private_ipv4', 'public_ipv4', 'public_ipv6', 'ssh_port', 'host_key', 'backend_cert']), [
            'hostname' => ['required', 'string', 'max:253', 'regex:/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/'],
            'private_ipv4' => ['required', 'ipv4', function (string $attribute, mixed $value, \Closure $fail) {
                if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) !== false) {
                    $fail('not private');
                }
            }],
            'public_ipv4' => ['nullable', 'ipv4'],
            'public_ipv6' => ['nullable', 'ipv6'],
            'ssh_port' => ['required', 'integer', 'between:1,65535'],
            'host_key' => ['required', 'string', 'max:200', fn (string $attribute, mixed $value, \Closure $fail) => HostKey::isValid((string) $value) ? null : $fail('invalid')],
            'backend_cert' => [$token->observed() ? 'prohibited' : 'required', 'string', 'max:8192', 'regex:/\A-----BEGIN CERTIFICATE-----\n([A-Za-z0-9+\/=]{1,76}\n){1,60}-----END CERTIFICATE-----\n?\z/'],
        ]);
        abort_if($validator->fails(), 422, 'invalid');
        $data = $validator->validated();
        // A code for the name of an existing server joins it again, e.g.
        // after an aborted run, but only the same machine: its pinned host
        // key must match. Otherwise a known address, the panel's included,
        // is taken.
        $hostKey = HostKey::normalize($data['host_key']);
        $again = Server::where('name', $token->name)->first();
        // A code from "Reconnect server" (E-210) belongs to one server and
        // may replace its host key; any other code keeps it.
        $replaces = $token->replace_key && $again !== null && $token->server_id === $again->getKey();
        abort_if($token->replace_key && ! $replaces, 409, 'other');
        abort_if($again !== null && ($again->hostsPanel() || (! $replaces && ! hash_equals((string) $again->host_key, $hostKey))), 409, 'other');
        // A server keeps its kind (E-215).
        abort_if($again !== null && $again->mode !== $token->mode, 409, 'other');
        $taken = Server::where(fn ($query) => $query->where('host', $data['private_ipv4'])->orWhere('private_ipv4', $data['private_ipv4']))
            ->when($again !== null, fn ($query) => $query->whereKeyNot($again->getKey()))->exists();
        abort_if($taken, 409, 'known');

        $server = DB::transaction(function () use ($token, $data, $hostKey, $again, $replaces) {
            // Used up first, so a second request with the same code fails.
            $used = ServerJoinToken::whereKey($token->getKey())->whereNull('used_at')->update(['used_at' => now()]);
            abort_if($used !== 1, 404);

            $server = $again ?? new Server;
            $previousKey = $again?->host_key_fingerprint;
            $server->forceFill([
                'name' => $token->name,
                'mode' => $token->mode,
                'host' => $data['private_ipv4'],
                'port' => (int) $data['ssh_port'],
                'host_key' => $hostKey,
                'hostname' => $data['hostname'],
                'public_ipv4' => $data['public_ipv4'] ?? null,
                'public_ipv6' => $data['public_ipv6'] ?? null,
                'private_ipv4' => $data['private_ipv4'],
                'backend_cert' => isset($data['backend_cert']) ? rtrim($data['backend_cert'], "\n")."\n" : null,
            ])->save();
            $token->forceFill(['server_id' => $server->getKey()])->save();
            Audit::record('server.joined', $server, ['name' => $server->name, 'private_ipv4' => $server->private_ipv4, 'hostname' => $server->hostname, 'again' => $again !== null, 'backup' => $token->backup, 'mode' => $server->mode], $token->user);
            if ($replaces && $previousKey !== $server->host_key_fingerprint) {
                Audit::record('server.host_key_replaced', $server, ['previous' => $previousKey, 'new' => $server->host_key_fingerprint], $token->user);
            }
            // An observed server: a first read of its updates proves SSH and
            // sudo; nothing else (E-215).
            if ($server->observed()) {
                ServerTask::start($server, ScriptCall::serverUpdates(), $token->user);

                return $server;
            }
            // Within the 60 seconds of the rollback (E-044).
            $confirmed = ServerTask::start($server, ScriptCall::firewallConfirm(), null);
            // The gateway's blocklists when it shares them (E-209).
            if ($server->blocklistSource() !== null) {
                ServerTask::start($server, ScriptCall::serverBlocklist([], []), null, after: $confirmed);
            }
            $this->setUpBackup($server, $token, $confirmed);

            return $server;
        });

        return $this->lines(['ok' => '1', 'server' => $server->name]);
    }

    /**
     * Backups like the panel server's (E-199): same Storage Box, directory
     * and schedule, but an own subaccount, set up once the firewall is
     * confirmed. A server joining again that already has a target gets its
     * key for the box again, since the machine may be new.
     */
    private function setUpBackup(Server $server, ServerJoinToken $token, ServerTask $after): void
    {
        $panel = Server::panelHost();
        if (! $server->backupConfigured() && $token->backup && $panel?->backupConfigured()) {
            $server->forceFill([
                'backup_box_id' => $panel->backup_box_id,
                'backup_box_name' => $panel->backup_box_name,
                'backup_host' => $panel->backup_host,
                'backup_path' => $panel->backup_path,
                'backup_external' => $panel->backup_external,
                'backup_time' => $panel->backup_time,
                'backup_interval' => $panel->backup_interval,
                'backup_keep_hourly' => $panel->backup_keep_hourly,
                'backup_keep_daily' => $panel->backup_keep_daily,
                'backup_keep_weekly' => $panel->backup_keep_weekly,
                'backup_keep_monthly' => $panel->backup_keep_monthly,
                'backup_subaccount_id' => null,
                'backup_account' => null,
                'backup_ready' => false,
            ])->save();
        }
        if ($server->backupConfigured()) {
            BackupTarget::setUp($server, $token->user, $after);
        }
    }

    private function token(Request $request): ServerJoinToken
    {
        $token = ServerJoinToken::findOpen($request->bearerToken());
        abort_if($token === null, 404);

        return $token;
    }

    /**
     * The panel's public SSH key, as the installer leaves it for the panel.
     */
    private function panelKey(): ?string
    {
        $file = (string) config('owpanel.ssh.public_key');
        $key = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return preg_match('#^ssh-ed25519 [A-Za-z0-9+/=]{60,100}( [A-Za-z0-9@._-]{1,64})?$#', $key) === 1 ? $key : null;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function lines(array $values): Response
    {
        $body = '';
        foreach ($values as $key => $value) {
            $body .= $key.'='.str_replace(["\r", "\n"], '', $value)."\n";
        }

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
