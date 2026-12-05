<?php

declare(strict_types=1);

namespace App\Services\Goodman\Platform;

use App\Services\Goodman\Bot\GoodmanBot;
use App\Services\Goodman\GoodmanConfig;
use App\Services\Goodman\Notifications\ServiceNotifications;
use App\Services\Goodman\Persistence\GoodmanDatabase;
use App\Services\Goodman\Telegram\TelegramApi;
use App\Services\Goodman\Telegram\TelegramError;
use Illuminate\Support\Facades\DB;
use RuntimeException;

trait ManagesProjects
{
    private function enabled(): bool
    {
        return GoodmanConfig::https($this->url) && strpbrk($this->url, '?#') === false
            && function_exists('sodium_crypto_secretbox') && preg_match('/^[a-f0-9]{64}$/iD', $this->key);
    }

    private function projectApi(array $project): TelegramApi
    {
        $packed = base64_decode($project['token'], true);
        if ($packed === false || strlen($packed) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('Повреждена запись токена подключённого бота.');
        }
        $nonce = substr($packed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $token = sodium_crypto_secretbox_open(
            substr($packed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, hex2bin($this->key),
        );
        if ($token === false) {
            throw new RuntimeException('Ключ GOODMAN_PROJECT_KEY не подходит для подключённого бота.');
        }

        return new TelegramApi($token);
    }

    public function bot(array $project, bool $managed = false): GoodmanBot
    {
        $api = $this->projectApi($project);
        $owner = $this->query('SELECT user_id FROM goodman_project_owners WHERE project_id = ?', [$project['id']])->fetchColumn();
        $admins = $owner === false ? $this->admins : [...$this->admins, (int) $owner];

        return new GoodmanBot(
            GoodmanDatabase::store((int) $project['id']),
            $api(...),
            $admins,
            '',
            '',
            $this->timezone,
            $managed ? ($this->controller)(...) : null,
            $managed ? (int) $project['id'] : null,
            $managed ? fn (int $user, string $kind, string $file) => $this->controller->transfer($api, $user, $kind, $file) : null,
            supportOwners: $owner === false ? $this->admins : [(int) $owner],
            checkoutConfig: GoodmanConfig::checkout((string) $project['id'], (bool) $project['enabled']),
        );
    }

    public function configureWebhook(int $id, bool $delete): void
    {
        $project = $this->checkoutProject((string) $id);
        if (! $project || ! $project['enabled']) {
            throw new RuntimeException('Активный проект с таким ID не найден.');
        }
        $api = $this->projectApi($project);
        if ($delete) {
            $api('deleteWebhook');

            return;
        }
        $api('setWebhook', [
            'url' => $this->url.'?project='.$project['route'],
            'secret_token' => $project['secret'],
            'allowed_updates' => GoodmanConfig::UPDATES,
            'max_connections' => 1,
        ]);
    }

    public function checkoutProject(string $id): ?array
    {
        if (! $this->enabled() || ! preg_match('/^[1-9][0-9]{0,17}$/D', $id)) {
            return null;
        }

        return $this->query('SELECT * FROM goodman_projects WHERE id = ?', [(int) $id])->fetch() ?: null;
    }

    public function webhookProject(string $route, string $secret): ?array
    {
        if (! $this->enabled() || ! preg_match('/^[a-f0-9]{32}$/D', $route)) {
            return null;
        }
        $project = $this->query('SELECT * FROM goodman_projects WHERE route = ? AND enabled = 1', [$route])->fetch();

        return $project && hash_equals($project['secret'], $secret) ? $project : null;
    }

    private function select(int $user, ?int $project): void
    {
        if ($project === null) {
            $this->query('DELETE FROM goodman_selections WHERE user_id = ?', [$user]);

            return;
        }
        $this->query(
            'INSERT INTO goodman_selections VALUES (?, ?) ON CONFLICT(user_id) DO UPDATE SET project_id = excluded.project_id',
            [$user, $project],
        );
    }

    private function send(int $user, string $text, array $rows): void
    {
        ($this->controller)('sendMessage', [
            'chat_id' => $user,
            'text' => $text,
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => ['inline_keyboard' => $rows],
        ]);
    }

    private function list(int $user, int $page = 0): void
    {
        $this->query('DELETE FROM goodman_announcement_drafts WHERE author_id = ?', [$user]);
        $buttons = [];
        if (! $this->enabled()) {
            $this->send($user, $this->authorUi($user, 'projects_need_config'), [
                [['text' => $this->authorUi($user, 'btn_home'), 'callback_data' => 'menu']],
            ]);

            return;
        }

        $this->select($user, null);
        $buttons = [];
        $limit = GoodmanConfig::PAGE + 1;
        $projects = $this->query(
            'SELECT p.id, p.username FROM goodman_projects p LEFT JOIN goodman_project_owners o ON o.project_id = p.id
             WHERE p.enabled = 1 AND (? = 1 OR o.user_id = ?) ORDER BY p.id LIMIT ? OFFSET ?',
            [(int) $this->platformAdmin($user), $user, $limit, $page * GoodmanConfig::PAGE],
        )->fetchAll();
        foreach (array_slice($projects, 0, GoodmanConfig::PAGE) as $project) {
            $buttons[] = [['text' => "🤖 @{$project['username']}", 'callback_data' => "p{$project['id']}|admin:0"]];
        }
        $buttons[] = [['text' => $this->authorUi($user, 'btn_add'), 'callback_data' => 'connect_project']];

        $navigation = [];
        if ($page > 0) {
            $navigation[] = ['text' => $this->authorUi($user, 'btn_back'), 'callback_data' => 'projects:'.($page - 1)];
        }
        if (count($projects) === $limit) {
            $navigation[] = ['text' => $this->authorUi($user, 'btn_next'), 'callback_data' => 'projects:'.($page + 1)];
        }
        if ($navigation) {
            $buttons[] = $navigation;
        }
        if ($this->platformAdmin($user)) {
            $buttons[] = [['text' => $this->authorUi($user, 'btn_announcements'), 'callback_data' => 'announcements']];
            $buttons[] = [['text' => $this->authorUi($user, 'btn_home'), 'callback_data' => 'menu']];
        }
        $this->send($user, $this->authorUi($user, 'projects_screen'), $buttons);
    }

    private function begin(int $user): void
    {
        if (! $this->enabled()) {
            $this->list($user);

            return;
        }
        $this->query('DELETE FROM goodman_announcement_drafts WHERE author_id = ?', [$user]);
        $this->select($user, 0);
        $this->send($user, $this->authorUi($user, 'connect_prompt'), [
            [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => 'projects']],
        ]);
    }

    private function attach(int $user, array $message): void
    {
        $token = trim($message['text'] ?? '');
        $back = [[['text' => $this->authorUi($user, 'btn_to_projects'), 'callback_data' => 'projects']]];

        if (! preg_match('/^([0-9]{1,18}):[A-Za-z0-9_-]{20,}$/D', $token, $matches)) {
            $this->send($user, $this->authorUi($user, 'connect_invalid_token'), $back);

            return;
        }
        try {
            ($this->controller)('deleteMessage', ['chat_id' => $user, 'message_id' => $message['message_id']]);
        } catch (TelegramError $exception) {
            $this->send($user, $this->authorUi($user, 'connect_delete_failed'), $back);

            return;
        }
        if ($matches[1] === explode(':', $this->controllerToken, 2)[0]) {
            $this->send($user, $this->authorUi($user, 'connect_is_controller'), $back);

            return;
        }

        try {
            $api = new TelegramApi($token);
            $identity = $api('getMe');
            $id = $identity['id'];
            $username = $identity['username'];
            $project = $this->query('SELECT * FROM goodman_projects WHERE id = ?', [$id])->fetch();
            if ($project && ! $this->mayManage($user, $id)) {
                $this->send($user, $this->authorUi($user, 'connect_other_owner'), $back);

                return;
            }
            $route = $project['route'] ?? bin2hex(random_bytes(16));
            $secret = $project['secret'] ?? bin2hex(random_bytes(32));
            $url = $this->url.'?project='.$route;

            $existing = $api('getWebhookInfo')['url'] ?? '';
            if ($existing !== '' && $existing !== $url) {
                $this->send($user, $this->authorUi($user, 'connect_has_webhook'), $back);

                return;
            }
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $encrypted = base64_encode($nonce.sodium_crypto_secretbox($token, $nonce, hex2bin($this->key)));
            DB::table('goodman_stores')->insertOrIgnore(['id' => $id]);
            $this->query(
                'INSERT INTO goodman_projects VALUES (?, ?, ?, ?, ?, 0)
                 ON CONFLICT(id) DO UPDATE SET username = excluded.username, token = excluded.token',
                [$id, $username, $encrypted, $route, $secret],
            );
            $this->database->transaction(function () use ($id, $user): void {
                if ($this->query('INSERT OR IGNORE INTO goodman_project_owners VALUES (?, ?)', [$id, $user])->rowCount()) {
                    $this->recordAuthor($user, time(), null, $id);
                }
            });
            $api('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => GoodmanConfig::UPDATES, 'max_connections' => 1]);
            $this->query('UPDATE goodman_projects SET enabled = 1 WHERE id = ?', [$id]);
            $this->select($user, null);
            $this->send($user, $this->authorUi($user, 'connect_success', ['username' => $username]), [
                [['text' => $this->authorUi($user, 'btn_manage_bot'), 'callback_data' => "p{$id}|admin:0"]],
                ...$back,
            ]);
        } catch (TelegramError $exception) {
            $this->send($user, $this->authorUi(
                $user,
                $exception->getCode() === 401 || $exception->getCode() === 404 ? 'connect_bad_token' : 'connect_failed',
            ), $back);
        }
    }

    private function detach(int $user, array $project, bool $confirmed): void
    {
        $id = (int) $project['id'];
        if (! $confirmed) {
            $this->send($user, $this->authorUi($user, 'disconnect_confirm_text', ['username' => $project['username']]), [
                [['text' => $this->authorUi($user, 'btn_confirm_disconnect'), 'callback_data' => "p{$id}|disconnect_confirm"]],
                [['text' => $this->authorUi($user, 'btn_cancel'), 'callback_data' => "p{$id}|admin:0"]],
            ]);

            return;
        }

        $api = $this->projectApi($project);
        $existing = $api('getWebhookInfo')['url'] ?? '';
        if ($existing === $this->url.'?project='.$project['route']) {
            $api('deleteWebhook');
        }
        $this->query('UPDATE goodman_projects SET enabled = 0 WHERE id = ?', [$id]);
        $this->query('DELETE FROM goodman_selections WHERE project_id = ?', [$id]);
        $this->send($user, $this->authorUi($user, 'disconnect_done', ['username' => $project['username']]), [
            [['text' => $this->authorUi($user, 'btn_to_projects'), 'callback_data' => 'projects']],
        ]);
    }

    private function platformAdmin(int $user): bool
    {
        return in_array($user, $this->admins, true);
    }

    private function mayManage(int $user, int $project): bool
    {
        return $this->platformAdmin($user) || $this->query(
            'SELECT 1 FROM goodman_project_owners WHERE project_id = ? AND user_id = ?', [$project, $user],
        )->fetchColumn() !== false;
    }

    private function registerAuthor(int $admin, string $args, bool $assign): void
    {
        $back = [[['text' => $this->authorUi($admin, 'btn_to_projects'), 'callback_data' => 'projects']]];
        if ($assign && ! preg_match('/^@([A-Za-z0-9_]{4,32})\s+([1-9][0-9]{0,17})$/D', $args, $match)) {
            $this->send($admin, $this->authorUi($admin, 'assign_author_usage'), $back);

            return;
        }
        $id = $assign ? $match[2] : $args;
        if (! preg_match('/^[1-9][0-9]{0,17}$/D', $id)) {
            $this->send($admin, $this->authorUi($admin, 'add_author_usage'), $back);

            return;
        }

        $project = $assign ? $this->query('SELECT id FROM goodman_projects WHERE LOWER(username) = LOWER(?)', [$match[1]])->fetchColumn() : false;
        if ($assign && $project === false) {
            $this->send($admin, $this->authorUi($admin, 'project_not_found'), $back);

            return;
        }
        $this->database->transaction(function () use ($admin, $id, $project): void {
            $this->recordAuthor((int) $id, null, $admin, $project === false ? null : (int) $project);
            if ($project !== false) {
                $this->query(
                    'INSERT INTO goodman_project_owners VALUES (?, ?) ON CONFLICT(project_id) DO UPDATE SET user_id = excluded.user_id',
                    [(int) $project, (int) $id],
                );
                $this->query('DELETE FROM goodman_selections WHERE project_id = ? AND user_id <> ?', [(int) $project, (int) $id]);
            }
        });
        $this->send($admin, $this->authorUi($admin, 'author_added', ['id' => $id]), [
            ...$back,
            [['text' => $this->authorUi($admin, 'btn_announcements'), 'callback_data' => 'announcements']],
        ]);
    }

    private function recordAuthor(int $user, ?int $seenAt, ?int $admin, ?int $project): void
    {
        $added = DB::table('goodman_platform_authors')->insertOrIgnore(['user_id' => $user, 'seen_at' => $seenAt]);
        if ($added) {
            ServiceNotifications::sellerRegistered($user, $admin, $project);
        } elseif ($seenAt !== null) {
            DB::table('goodman_platform_authors')->where('user_id', $user)->whereNull('seen_at')->update(['seen_at' => $seenAt]);
        }
    }
}
