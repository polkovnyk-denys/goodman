<?php

declare(strict_types=1);

namespace App\Services\Goodman\Platform;

use App\Services\Goodman\GoodmanLocale;
use App\Services\Goodman\Notifications\ServiceNotifications;
use App\Services\Goodman\Payments\GoodmanCheckout;
use DateTimeZone;
use PDO;

trait AuthorAccount
{
    private const ACCOUNT_TIMEZONES = [
        'UTC',
        'Europe/Kyiv',
        'Europe/Moscow',
        'Europe/Warsaw',
        'Europe/London',
        'Asia/Almaty',
        'Asia/Tashkent',
        'Asia/Dubai',
        'America/New_York',
    ];

    private function sellerKeyboard(): array
    {
        return [
            'keyboard' => [
                [['text' => '🗂️ Мои проекты'], ['text' => '📚 Обучение']],
                [['text' => '👤 Мой аккаунт'], ['text' => '🤝 Поддержка']],
            ],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    private function sendSellerKeyboard(int $user, string $text): void
    {
        ($this->controller)('sendMessage', [
            'chat_id' => $user,
            'text' => $text,
            'reply_markup' => $this->sellerKeyboard(),
        ]);
    }

    private function sellerMenuAction(string $text): ?string
    {
        $normalized = str_replace("\u{FE0F}", '', trim($text));

        return match ($normalized) {
            '🗂 Мои проекты' => 'projects',
            '📚 Обучение' => 'training',
            '👤 Мой аккаунт' => 'account',
            '🤝 Поддержка' => 'support',
            default => null,
        };
    }

    private function ensureAuthorProfile(int $user): array
    {
        $profile = $this->query('SELECT * FROM goodman_platform_authors WHERE user_id = ?', [$user])->fetch();
        if (! $profile) {
            $this->query('INSERT OR IGNORE INTO goodman_platform_authors (user_id, seen_at) VALUES (?, ?)', [$user, time()]);
            $profile = $this->query('SELECT * FROM goodman_platform_authors WHERE user_id = ?', [$user])->fetch();
        }

        return $profile ?: [
            'user_id' => $user, 'lang' => null, 'timezone' => null, 'email' => null,
            'api_token_hash' => null, 'api_token_preview' => null, 'input_state' => null,
        ];
    }

    private function setAuthorInputState(int $user, ?string $state): void
    {
        $this->ensureAuthorProfile($user);
        $this->query('UPDATE goodman_platform_authors SET input_state = ? WHERE user_id = ?', [$state, $user]);
    }

    private function showAccount(int $user): void
    {
        $this->select($user, null);
        $this->setAuthorInputState($user, null);
        $profile = $this->ensureAuthorProfile($user);
        $lang = GoodmanLocale::resolve($profile['lang'] ?? GoodmanLocale::DEFAULT);
        $langName = GoodmanLocale::NAMES[$lang];
        $tz = ($profile['timezone'] ?? '') !== '' ? $profile['timezone'] : $this->timezone->getName();
        $email = ($profile['email'] ?? '') !== '' ? $profile['email'] : 'Отсутствует';

        $projectIds = $this->platformAdmin($user)
            ? array_map('intval', $this->query('SELECT id FROM goodman_projects WHERE enabled = 1')->fetchAll(PDO::FETCH_COLUMN))
            : array_map('intval', $this->query(
                'SELECT p.id FROM goodman_projects p JOIN goodman_project_owners o ON o.project_id = p.id WHERE p.enabled = 1 AND o.user_id = ?',
                [$user],
            )->fetchAll(PDO::FETCH_COLUMN));

        $usdTurnoverCents = 0;
        $starsTurnover = 0;
        if ($projectIds !== []) {
            $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
            $usdTurnoverCents = (int) $this->query(
                "SELECT COALESCE(SUM(o.cents), 0)
                 FROM goodman_external_orders o
                 LEFT JOIN goodman_external_order_context x ON x.store_id = o.store_id AND x.order_id = o.id
                 WHERE o.store_id IN ({$placeholders}) AND o.state = 'paid' AND o.provider NOT IN ('test', 'promo')
                   AND COALESCE(x.currency, 'USD') = 'USD'",
                $projectIds,
            )->fetchColumn();
            $starsTurnover = (int) $this->query(
                "SELECT COALESCE(SUM(o.stars), 0)
                 FROM goodman_payments p
                 JOIN goodman_orders o ON o.store_id = p.store_id AND o.payload = p.payload
                 WHERE p.store_id IN ({$placeholders}) AND p.refunded_at IS NULL",
                $projectIds,
            )->fetchColumn();
        }
        $turnoverText = GoodmanCheckout::textAmount($usdTurnoverCents).' $'.($starsTurnover > 0 ? " + {$starsTurnover} ⭐" : '');
        $apiStatus = ($profile['api_token_preview'] ?? '') !== '' ? $profile['api_token_preview'] : 'не выпущен';

        $text = "👤 Мой аккаунт\n\n"
            ."— ID: {$user}\n"
            ."— Язык (интерфейс): {$langName}\n"
            ."— Часовой пояс: {$tz}\n"
            ."— Почта: {$email}\n"
            ."— API-токен: {$apiStatus}\n"
            ."— Баланс: 0 $\n\n"
            ."Проекты:\n"
            .'— Активных проектов: '.count($projectIds)."\n"
            ."— Оборот проектов: {$turnoverText}\n\n"
            ."Партнёрская программа:\n"
            ."— Партнёров: 0\n"
            .'— Партнёрский баланс: 0 $';

        $this->send($user, $text, [
            [['text' => '🌐 Язык', 'callback_data' => 'acc_lang'], ['text' => '🌐 Часовой пояс', 'callback_data' => 'acc_tz']],
            [['text' => '✉️ Основная почта', 'callback_data' => 'acc_email'], ['text' => '⚙️ API', 'callback_data' => 'acc_api']],
            [['text' => '🗂️ Мои проекты', 'callback_data' => 'projects']],
        ]);
    }

    private function showTraining(int $user): void
    {
        $this->select($user, null);
        $this->setAuthorInputState($user, null);
        $text = "📚 Обучение\n\n"
            ."Для изучения функционала и возможностей платформы используйте инструкции по подключению ботов, настройке курсов, автоворонки и платёжных систем.\n"
            ."Видеоинструкции и база знаний будут добавлены в ближайших обновлениях.\n\n"
            .'Если у вас что-то не получается или есть вопросы — напишите в поддержку, мы обязательно поможем.';

        $this->send($user, $text, [
            [['text' => '🤝 Написать в поддержку', 'callback_data' => 'acc_support']],
            [['text' => '🗂️ Мои проекты', 'callback_data' => 'projects']],
        ]);
    }

    private function sendWelcomeLanguagePicker(int $user): void
    {
        $this->setAuthorInputState($user, null);
        $buttons = array_map(
            static fn (string $code, string $name): array => [
                'text' => $name,
                'callback_data' => "acc_start_lang:{$code}",
            ],
            array_keys(GoodmanLocale::NAMES),
            array_values(GoodmanLocale::NAMES),
        );
        $this->send($user, 'Выберите язык / Choose a language', array_chunk($buttons, 2));
    }

    private function accountLanguageMenu(int $user): void
    {
        $this->setAuthorInputState($user, null);
        $profile = $this->ensureAuthorProfile($user);
        $current = GoodmanLocale::resolve($profile['lang'] ?? GoodmanLocale::DEFAULT);
        $buttons = array_map(
            static fn (string $code, string $name): array => [
                'text' => ($code === $current ? '● ' : '').$name,
                'callback_data' => "acc_lang_set:{$code}",
            ],
            array_keys(GoodmanLocale::NAMES),
            array_values(GoodmanLocale::NAMES),
        );
        $rows = array_chunk($buttons, 2);
        $rows[] = [['text' => '← Назад', 'callback_data' => 'acc_home']];
        $this->send($user, '🌐 Язык вашего интерфейса: '.GoodmanLocale::NAMES[$current]." ({$current})\nВыберите удобный язык интерфейса.", $rows);
    }

    private function setAccountLanguage(int $user, string $locale): void
    {
        if (! GoodmanLocale::supports($locale)) {
            return;
        }
        $this->ensureAuthorProfile($user);
        $this->query('UPDATE goodman_platform_authors SET lang = ? WHERE user_id = ?', [$locale, $user]);
        $this->accountLanguageMenu($user);
    }

    private function accountTimezoneMenu(int $user): void
    {
        $this->setAuthorInputState($user, null);
        $profile = $this->ensureAuthorProfile($user);
        $current = ($profile['timezone'] ?? '') !== '' ? $profile['timezone'] : $this->timezone->getName();
        $rows = [];
        foreach (array_chunk(self::ACCOUNT_TIMEZONES, 2) as $pair) {
            $rows[] = array_map(
                static fn (string $tz): array => [
                    'text' => ($tz === $current ? '● ' : '').$tz,
                    'callback_data' => "acc_tz_set:{$tz}",
                ],
                $pair,
            );
        }
        $rows[] = [['text' => '✏️ Ввести вручную (IANA)', 'callback_data' => 'acc_tz_input']];
        $rows[] = [['text' => '← Назад', 'callback_data' => 'acc_home']];
        $this->send($user, "🌐 Часовой пояс аккаунта\n\nТекущий часовой пояс: {$current}", $rows);
    }

    private function setAccountTimezone(int $user, string $tz): void
    {
        if (! in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            return;
        }
        $this->ensureAuthorProfile($user);
        $this->query('UPDATE goodman_platform_authors SET timezone = ? WHERE user_id = ?', [$tz, $user]);
        $this->accountTimezoneMenu($user);
    }

    private function beginAccountTimezoneInput(int $user): void
    {
        $this->setAuthorInputState($user, 'timezone');
        $this->send($user, 'Отправьте название часового пояса в формате IANA, например Europe/Kyiv, Europe/Moscow или Asia/Dubai.', [
            [['text' => '❌ Отмена', 'callback_data' => 'acc_tz']],
        ]);
    }

    private function beginAccountEmailInput(int $user): void
    {
        $profile = $this->ensureAuthorProfile($user);
        $this->setAuthorInputState($user, 'email');
        $current = ($profile['email'] ?? '') !== '' ? $profile['email'] : 'не указана';
        $this->send($user, "✉️ Основная почта аккаунта\nТекущая почта: {$current}\n\nОтправьте новый адрес электронной почты или «-» для удаления.", [
            [['text' => '❌ Отмена', 'callback_data' => 'acc_home']],
        ]);
    }

    private function accountApiMenu(int $user, ?string $newToken = null): void
    {
        $this->setAuthorInputState($user, null);
        $profile = $this->ensureAuthorProfile($user);
        $projectIds = $this->query(
            'SELECT p.id, p.username FROM goodman_projects p JOIN goodman_project_owners o ON o.project_id = p.id WHERE p.enabled = 1 AND o.user_id = ? ORDER BY p.id',
            [$user],
        )->fetchAll();
        $projectsList = $projectIds !== []
            ? implode("\n", array_map(static fn (array $p): string => "— @{$p['username']} (store ID: {$p['id']})", $projectIds))
            : '— нет подключённых проектов';

        $status = ($profile['api_token_preview'] ?? '') !== '' ? $profile['api_token_preview'] : 'не выпущен';
        $text = "⚙️ API аккаунта\n\n"
            ."Токен: {$status}\n"
            ."Заголовок авторизации:\nAuthorization: Bearer <ваш_токен>\n\n"
            ."Доступные маршруты:\n"
            ."GET /api/goodman/stores/{store}/customers\n"
            ."GET /api/goodman/stores/{store}/courses\n"
            ."GET /api/goodman/stores/{store}/orders\n\n"
            ."Ваши проекты:\n{$projectsList}";
        if ($newToken !== null) {
            $text = "⚙️ Новый API-токен выпущен\n\nСохраните токен сейчас (повторно целиком не показывается):\n{$newToken}\n\n"
                ."Authorization: Bearer {$newToken}";
        }

        $buttons = [
            [['text' => ($profile['api_token_preview'] ?? '') !== '' ? '🔄 Перевыпустить токен' : '🔑 Выпустить токен', 'callback_data' => 'acc_api_gen']],
        ];
        if (($profile['api_token_preview'] ?? '') !== '') {
            $buttons[] = [['text' => '🗑 Отозвать токен', 'callback_data' => 'acc_api_revoke']];
        }
        $buttons[] = [['text' => '← Назад', 'callback_data' => 'acc_home']];
        $this->send($user, $text, $buttons);
    }

    private function generateAccountApiToken(int $user): void
    {
        $this->ensureAuthorProfile($user);
        $token = 'gm_'.bin2hex(random_bytes(24));
        $hash = hash('sha256', $token);
        $preview = substr($token, 0, 8).'…'.substr($token, -4);
        $this->query(
            'UPDATE goodman_platform_authors SET api_token_hash = ?, api_token_preview = ? WHERE user_id = ?',
            [$hash, $preview, $user],
        );
        $this->accountApiMenu($user, $token);
    }

    private function revokeAccountApiToken(int $user): void
    {
        $this->ensureAuthorProfile($user);
        $this->query('UPDATE goodman_platform_authors SET api_token_hash = NULL, api_token_preview = NULL WHERE user_id = ?', [$user]);
        $this->accountApiMenu($user);
    }

    private function handleAuthorInputState(int $user, string $text): bool
    {
        $profile = $this->query('SELECT input_state FROM goodman_platform_authors WHERE user_id = ?', [$user])->fetch();
        $state = $profile['input_state'] ?? null;
        if ($state === null) {
            return false;
        }
        if ($state === 'email') {
            if ($text === '-') {
                $this->query('UPDATE goodman_platform_authors SET email = NULL, input_state = NULL WHERE user_id = ?', [$user]);
                $this->showAccount($user);

                return true;
            }
            $email = ServiceNotifications::email($text);
            if ($email === null) {
                $this->send($user, 'Проверьте адрес электронной почты и попробуйте ещё раз.', [
                    [['text' => '❌ Отмена', 'callback_data' => 'acc_home']],
                ]);

                return true;
            }
            $this->query('UPDATE goodman_platform_authors SET email = ?, input_state = NULL WHERE user_id = ?', [$email, $user]);
            $this->showAccount($user);

            return true;
        }
        if ($state === 'timezone') {
            if (! in_array($text, DateTimeZone::listIdentifiers(), true)) {
                $this->send($user, 'Неизвестный часовой пояс. Пример: Europe/Kyiv, Europe/Moscow, UTC.', [
                    [['text' => '❌ Отмена', 'callback_data' => 'acc_tz']],
                ]);

                return true;
            }
            $this->query('UPDATE goodman_platform_authors SET timezone = ?, input_state = NULL WHERE user_id = ?', [$text, $user]);
            $this->accountTimezoneMenu($user);

            return true;
        }

        return false;
    }

    private function isAccountCallbackData(string $data): bool
    {
        return in_array($data, ['acc_home', 'acc_lang', 'acc_tz', 'acc_tz_input', 'acc_email', 'acc_api', 'acc_api_gen', 'acc_api_revoke', 'acc_training', 'acc_support'], true)
            || str_starts_with($data, 'acc_lang_set:') || str_starts_with($data, 'acc_start_lang:') || str_starts_with($data, 'acc_tz_set:');
    }

    private function handleAccountCallback(int $user, string $data, ?array $callback): bool
    {
        if ($this->isAccountCallbackData($data)) {
            $this->answer($callback);
            if ($data === 'acc_home') {
                $this->showAccount($user);
            } elseif ($data === 'acc_lang') {
                $this->accountLanguageMenu($user);
            } elseif (str_starts_with($data, 'acc_start_lang:')) {
                $locale = substr($data, strlen('acc_start_lang:'));
                if (GoodmanLocale::supports($locale)) {
                    $this->query(
                        'INSERT INTO goodman_subscribers (store_id, user_id, lang, started_at) VALUES (0, ?, ?, ?)
                         ON CONFLICT(store_id, user_id) DO UPDATE SET lang = excluded.lang',
                        [$user, $locale, time()],
                    );
                    $this->startSellerSession($user, $locale);
                }
            } elseif (str_starts_with($data, 'acc_lang_set:')) {
                $this->setAccountLanguage($user, substr($data, strlen('acc_lang_set:')));
            } elseif ($data === 'acc_tz') {
                $this->accountTimezoneMenu($user);
            } elseif (str_starts_with($data, 'acc_tz_set:')) {
                $this->setAccountTimezone($user, substr($data, strlen('acc_tz_set:')));
            } elseif ($data === 'acc_tz_input') {
                $this->beginAccountTimezoneInput($user);
            } elseif ($data === 'acc_email') {
                $this->beginAccountEmailInput($user);
            } elseif ($data === 'acc_api') {
                $this->accountApiMenu($user);
            } elseif ($data === 'acc_api_gen') {
                $this->generateAccountApiToken($user);
            } elseif ($data === 'acc_api_revoke') {
                $this->revokeAccountApiToken($user);
            } elseif ($data === 'acc_training') {
                $this->showTraining($user);
            } elseif ($data === 'acc_support') {
                $this->openSellerSupport($user, $callback);
            }

            return true;
        }

        return false;
    }

    private function openSellerSupport(int $user, ?array $callback = null, ?array $originalUpdate = null): void
    {
        $this->select($user, null);
        $this->setAuthorInputState($user, null);
        if ($this->supportHandler !== null) {
            $update = $originalUpdate ?? [
                'update_id' => $callback ? -abs((int) crc32((string) $callback['id'])) : random_int(1000000, 999999999),
                'message' => [
                    'message_id' => 0,
                    'text' => '/support',
                    'chat' => ['id' => $user, 'type' => 'private'],
                    'date' => time(),
                ],
            ];
            if (isset($update['message'])) {
                $update['message']['text'] = '/support';
            }
            ($this->supportHandler)($update);

            return;
        }
        $this->send($user, 'Для связи с поддержкой используйте команду /support.', []);
    }
}
