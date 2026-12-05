<?php

declare(strict_types=1);

namespace App\Services\Goodman\Bot;

use App\Services\Goodman\GoodmanConfig;
use App\Services\Goodman\GoodmanLocale;
use App\Services\Goodman\Telegram\TelegramError;
use DateTimeZone;
use PDO;

trait ChatBotAdministration
{
    private const POPULAR_TIMEZONES = [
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

    private function setSetting(string $name, string $value): void
    {
        $this->query(
            'INSERT INTO goodman_bot_settings (store_id, name, value) VALUES ({{store}}, ?, ?) ON CONFLICT(store_id, name) DO UPDATE SET value = excluded.value',
            [$name, $value],
        );
    }

    private function storeTimezone(): DateTimeZone
    {
        $tz = $this->setting('timezone');
        if ($tz !== '' && in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            return new DateTimeZone($tz);
        }

        return $this->timezone;
    }

    private function protectContentEnabled(): bool
    {
        return $this->setting('protect_content', '0') === '1';
    }

    private function requiredSubscriptionEnabled(): bool
    {
        return $this->setting('required_sub_enabled', '0') === '1';
    }

    private function chatBotMenu(int $user): void
    {
        $this->saveSession($user, null);
        $text = "🤖 Чат-бот\nУправление ботом, сообщениями, трафиком, защитой и монетизацией.";
        $this->send($user, $text, [
            [$this->button('🤖 Чат-боты', 'cb_bots'), $this->button('🌐 Язык', 'cb_lang')],
            [$this->button('🌐 Часовой пояс', 'cb_tz'), $this->button('✉️ Сообщения от бота', 'cb_msgs:menu')],
            [$this->button('🏷 UTM-метки', 'cb_utm:0'), $this->button('🪪 Формы', 'cb_forms:0')],
            [$this->button('📬 Рассылка', 'broadcast:0'), $this->button('👥 Реферальная программа', 'cb_ref')],
            [$this->button('🛡️ Защита контента', 'cb_protect'), $this->button('🎫 Обязательная подписка', 'cb_sub')],
            [$this->button('🎊 Подарить подписку', 'cb_gift'), $this->button('💸 Донаты', 'cb_donate')],
            [$this->button('🎁 Промокоды', 'cb_promo:0')],
            [$this->button('← Назад', 'admin:0')],
        ]);
    }

    private function chatBotsMenu(int $user): void
    {
        $this->saveSession($user, null);
        if ($this->project !== null) {
            $text = "🤖 Управление чат-ботом проекта (#{$this->project})\n\n"
                .'Вы можете настроить условия покупки и поддержку, переключиться к другим подключённым ботам или отключить этот проект.';
            $this->send($user, $text, [
                [$this->button('🤖 К списку ботов', 'menu')],
                [$this->button('📄 Условия и поддержка', 'settings')],
                [$this->button('🔌 Отключить проект', 'disconnect')],
                [$this->button('← Назад', 'cb_menu')],
            ]);

            return;
        }

        $buttons = [];
        if ($this->allowProjects) {
            $buttons[] = [$this->button('🤖 Подключённые боты', 'projects')];
        }
        $buttons[] = [$this->button('📄 Условия и поддержка', 'settings')];
        $buttons[] = [$this->button('← Назад', 'cb_menu')];
        $this->send($user, "🤖 Чат-боты\nУправление основным ботом и подключёнными проектами.", $buttons);
    }

    private function languageSettingsMenu(int $user): void
    {
        $this->saveSession($user, null);
        $default = $this->sellingLocale();
        $ask = $this->setting('ask_language', '1') === '1';
        $text = "🌐 Язык продаж курсов\n\n"
            .'Текущий язык продаж и сообщений клиентам: '.GoodmanLocale::NAMES[$default]." ({$default})\n"
            .'Выбор языка учеником при /start: '.($ask ? 'включён' : 'выключен')."\n\n"
            .'Язык вашего интерфейса в главном боте не зависит от выбранного здесь языка продаж — например, вы можете пользоваться интерфейсом на одном языке, а продавать курсы на английском.';
        $toggle = $ask ? 'off' : 'on';
        $langButtons = array_map(
            fn (string $code, string $name): array => $this->button(($code === $default ? '● ' : '').$name, "cb_lang_set:{$code}"),
            array_keys(GoodmanLocale::NAMES),
            array_values(GoodmanLocale::NAMES),
        );
        $this->send($user, $text, [
            ...array_chunk($langButtons, 2),
            [$this->button($ask ? '🔴 Выключить выбор языка на /start' : '🟢 Включить выбор языка на /start', "cb_lang_ask:{$toggle}")],
            [$this->button('✉️ Сообщения от бота', 'cb_msgs:menu')],
            [$this->button('← Назад', 'cb_menu')],
        ]);
    }

    private function selectSellingLanguage(int $user, string $locale): void
    {
        if (! GoodmanLocale::supports($locale)) {
            return;
        }
        $this->setSetting('default_language', $locale);
        $this->languageSettingsMenu($user);
    }

    private function toggleAskLanguage(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('ask_language', $argument === 'on' ? '1' : '0');
        $this->languageSettingsMenu($user);
    }

    private function timezoneMenu(int $user): void
    {
        $this->saveSession($user, null);
        $current = $this->storeTimezone()->getName();
        $buttons = [];
        foreach (array_chunk(self::POPULAR_TIMEZONES, 2) as $row) {
            $buttons[] = array_map(
                fn (string $tz): array => $this->button(($tz === $current ? '● ' : '').$tz, "cb_tz_set:{$tz}"),
                $row,
            );
        }
        $buttons[] = [$this->button('✏️ Ввести часовой пояс вручную', 'cb_tz_input')];
        $buttons[] = [$this->button('← Назад', 'cb_menu')];
        $this->send($user, "🌐 Часовой пояс бота\n\nТекущий пояс: {$current}\nИспользуется при отображении дат открытия уроков и окончания доступа.", $buttons);
    }

    private function selectTimezone(int $user, string $tz): void
    {
        if (! in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            return;
        }
        $this->setSetting('timezone', $tz);
        $this->timezoneMenu($user);
    }

    private function beginTimezoneInput(int $user): void
    {
        $this->saveSession($user, ['type' => 'timezone']);
        $this->send($user, 'Отправьте название часового пояса в формате IANA, например Europe/Kyiv, Europe/Moscow или Asia/Dubai.', [
            [$this->button('❌ Отмена', 'cb_tz')],
        ]);
    }

    private function saveTimezoneInput(int $user, string $text): void
    {
        if (! in_array($text, DateTimeZone::listIdentifiers(), true)) {
            $this->send($user, 'Неизвестный часовой пояс. Пример: Europe/Kyiv, Europe/Berlin, UTC.');

            return;
        }
        $this->setSetting('timezone', $text);
        $this->timezoneMenu($user);
    }

    private function protectContentMenu(int $user): void
    {
        $this->saveSession($user, null);
        $enabled = $this->protectContentEnabled();
        $text = "🛡️ Защита контента\n\n"
            ."Статус защиты от копирования и пересылки: ".($enabled ? 'включена' : 'выключена').".\n\n"
            ."Когда защита включена, уроки, файлы, приветствия, рассылки и ссылки-приглашения отправляются ученикам с запретом сохранения и пересылки (protect_content).\n"
            .'Закрытые каналы и группы дополнительно защищены индивидуальными заявками на вступление.';
        $toggle = $enabled ? 'off' : 'on';
        $this->send($user, $text, [
            [$this->button($enabled ? '🔓 Выключить защиту' : '🛡️ Включить защиту', "cb_protect_toggle:{$toggle}")],
            [$this->button('← Назад', 'cb_menu')],
        ]);
    }

    private function toggleProtectContent(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('protect_content', $argument === 'on' ? '1' : '0');
        $this->protectContentMenu($user);
    }

    private function requiredSubscriptionMenu(int $user): void
    {
        $this->saveSession($user, null);
        $enabled = $this->requiredSubscriptionEnabled();
        $chats = $this->query('SELECT * FROM {{read:required_chats}} ORDER BY chat_id')->fetchAll();
        $text = "🎫 Обязательная подписка\n\n"
            .'Статус: '.($enabled ? 'включена' : 'выключена')."\n"
            .'Каналов/групп в списке: '.count($chats)."\n\n"
            .'Ученик перед использованием бота должен быть подписан на добавленные каналы или группы (кроме активации уже оплаченного заказа).';
        $toggle = $enabled ? 'off' : 'on';
        $buttons = [
            [$this->button($enabled ? '🔴 Выключить проверку' : '🟢 Включить проверку', "cb_sub_toggle:{$toggle}")],
        ];
        if (count($chats) < 5) {
            $buttons[] = [$this->button('➕ Добавить канал или группу', 'cb_sub_add')];
        }
        foreach ($chats as $chat) {
            $buttons[] = [$this->button('🗑 Удалить · '.$chat['title'], "cb_sub_del:{$chat['chat_id']}")];
        }
        $buttons[] = [$this->button('← Назад', 'cb_menu')];
        $this->send($user, $text, $buttons);
    }

    private function toggleRequiredSubscription(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('required_sub_enabled', $argument === 'on' ? '1' : '0');
        $this->requiredSubscriptionMenu($user);
    }

    private function beginAddRequiredChat(int $user): void
    {
        $this->saveSession($user, ['type' => 'required_chat']);
        $this->send($user, "Отправьте @username публичного канала/группы или числовой ID и ссылку-приглашение через пробел (например: -1001234567890 https://t.me/+xxxx).\nБот должен быть администратором этого канала или группы.", [
            [$this->button('❌ Отмена', 'cb_sub')],
        ]);
    }

    private function saveRequiredChat(int $user, string $text): void
    {
        $parts = preg_split('/\s+/u', trim($text), 2);
        $target = $parts[0] ?? '';
        $inviteUrl = trim($parts[1] ?? '');
        if (! preg_match('/^(?:-[1-9][0-9]{1,17}|@[A-Za-z0-9_]{4,32})$/D', $target)) {
            $this->send($user, 'Укажите @username или числовой ID канала/группы (начинается с -100).');

            return;
        }
        try {
            $info = ($this->api)('getChat', ['chat_id' => $target[0] === '@' ? $target : (int) $target]);
            $me = ($this->api)('getMe');
            $member = ($this->api)('getChatMember', ['chat_id' => $info['id'], 'user_id' => $me['id']]);
            if (! in_array($info['type'] ?? '', ['channel', 'supergroup', 'group'], true)
                || ! in_array($member['status'] ?? '', ['administrator', 'creator'], true)) {
                $this->send($user, 'Добавьте бота администратором в этот канал или группу и попробуйте снова.');

                return;
            }
            if ($inviteUrl === '' && ! empty($info['username'])) {
                $inviteUrl = 'https://t.me/'.$info['username'];
            }
            if ($inviteUrl === '' && ! empty($info['invite_link'])) {
                $inviteUrl = $info['invite_link'];
            }
            if ($inviteUrl === '' && ! empty($member['can_invite_users'])) {
                $inviteUrl = ($this->api)('createChatInviteLink', ['chat_id' => $info['id']])['invite_link'] ?? '';
            }
            if (! GoodmanConfig::https($inviteUrl)) {
                $this->send($user, 'Для закрытого чата укажите HTTPS-ссылку приглашения через пробел после ID.');

                return;
            }
            $title = mb_strimwidth((string) ($info['title'] ?? $target), 0, 60, '…');
            $this->query(
                'INSERT INTO goodman_required_chats (store_id, chat_id, title, invite_url) VALUES ({{store}}, ?, ?, ?)
                 ON CONFLICT(store_id, chat_id) DO UPDATE SET title = excluded.title, invite_url = excluded.invite_url',
                [(int) $info['id'], $title, $inviteUrl],
            );
            $this->requiredSubscriptionMenu($user);
        } catch (TelegramError $exception) {
            if (! in_array($exception->getCode(), [400, 403], true)) {
                throw $exception;
            }
            $this->send($user, 'Не удалось проверить канал или группу. Проверьте ID/username и права бота.');
        }
    }

    private function deleteRequiredChat(int $user, string $argument): void
    {
        if (! preg_match('/^-[1-9][0-9]{1,17}$/D', $argument)) {
            return;
        }
        $this->query('DELETE FROM goodman_required_chats WHERE {{store}} = store_id AND chat_id = ?', [(int) $argument]);
        $this->requiredSubscriptionMenu($user);
    }

    private function utmList(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = GoodmanConfig::PAGE + 1;
        $links = $this->query(
            'SELECT l.*, (SELECT COUNT(*) FROM {{read:utm_visits:v}} WHERE v.utm_id = l.id) AS leads
             FROM {{read:utm_links:l}} ORDER BY l.id DESC LIMIT ? OFFSET ?',
            [$limit, $page * GoodmanConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button('➕ Создать UTM-метку', 'cb_utm_new')]];
        foreach (array_slice($links, 0, GoodmanConfig::PAGE) as $link) {
            $buttons[] = [$this->button("{$link['name']} · {$link['clicks']} / {$link['leads']}", "cb_utm_info:{$link['id']}")];
        }
        $this->send($user, '🏷 UTM-метки для отслеживания источников трафика', $this->pages(
            $user, $buttons, 'cb_utm:', $page, count($links) === $limit, [$this->button('← Назад', 'cb_menu')],
        ));
    }

    private function beginUtmCreate(int $user): void
    {
        $this->saveSession($user, ['type' => 'utm', 'step' => 'name']);
        $this->send($user, 'Введите название источника трафика (например, Telegram Ads), до 40 символов.', [
            [$this->button('❌ Отмена', 'cb_utm:0')],
        ]);
    }

    private function utmSession(int $user, string $step): ?array
    {
        $row = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);
        $session = $row ? json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR) : null;

        return ($session['type'] ?? '') === 'utm' && ($session['step'] ?? '') === $step ? $session : null;
    }

    private function utmInput(int $user, array $session, string $text): void
    {
        if ($session['step'] === 'name') {
            if ($text === '' || mb_strlen($text) > 40 || str_contains($text, "\n")) {
                $this->send($user, 'Введите название одной строкой, до 40 символов.');

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'code', 'name' => $text]);
            $this->send($user, 'Отправьте код метки (латиница, цифры, _ или -, до 32 символов) или «-» для автогенерации.', [
                [$this->button('❌ Отмена', 'cb_utm:0')],
            ]);

            return;
        }
        if ($session['step'] === 'code') {
            $code = $text === '-' ? substr(bin2hex(random_bytes(5)), 0, 10) : $text;
            if (! preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $code)) {
                $this->send($user, 'Код должен содержать от 1 до 32 символов: латинские буквы, цифры, _ или -.');

                return;
            }
            if ($this->row('SELECT 1 FROM {{read:utm_links}} WHERE code = ?', [$code])) {
                $this->send($user, 'Такой код уже используется. Введите другой.');

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'course', 'code' => $code]);
            $this->send($user, 'Отправьте числовой ID курса, чтобы вести трафик сразу на курс, или нажмите кнопку для перехода в главное меню.', [
                [$this->button('🏠 На главное меню', 'cb_utm_target:0')],
                [$this->button('❌ Отмена', 'cb_utm:0')],
            ]);

            return;
        }
        if ($session['step'] === 'course') {
            if (! ctype_digit($text) || ((int) $text > 0 && ! $this->getCourse((int) $text))) {
                $this->send($user, 'Укажите существующий ID курса или 0.');

                return;
            }
            $this->createUtmLink($user, $session, (int) $text);
        }
    }

    private function selectUtmTarget(int $user, int $course): void
    {
        $session = $this->utmSession($user, 'course');
        if (! $session || ($course > 0 && ! $this->getCourse($course))) {
            return;
        }
        $this->createUtmLink($user, $session, $course);
    }

    private function createUtmLink(int $user, array $session, int $course): void
    {
        $id = $this->transaction(function () use ($session, $course): int {
            $this->query(
                'INSERT INTO goodman_utm_links (store_id, id, code, name, course_id, clicks, created_at)
                 VALUES ({{store}}, {{next:utm_links}}, ?, ?, ?, 0, ?)',
                [$session['code'], $session['name'], $course, time()],
            );

            return (int) $this->database->lastInsertId();
        });
        $this->saveSession($user, null);
        $this->utmInfo($user, $id);
    }

    private function utmInfo(int $user, int $id): void
    {
        $link = $this->row('SELECT * FROM {{read:utm_links}} WHERE id = ?', [$id]);
        if (! $link) {
            $this->utmList($user, 0);

            return;
        }
        $visits = $this->row(
            'SELECT COUNT(*) AS unique_users, COALESCE(SUM(is_new), 0) AS new_users FROM {{read:utm_visits}} WHERE utm_id = ?',
            [$id],
        );
        $enrollments = (int) $this->query(
            'SELECT COUNT(*) FROM {{read:enrollments:e}} JOIN {{read:subscribers:s}} USING (user_id) WHERE s.utm_id = ?',
            [$id],
        )->fetchColumn();
        $starsSales = $this->row(
            'SELECT COUNT(p.id) AS count, COALESCE(SUM(o.stars), 0) AS total
             FROM {{read:payments:p}} JOIN {{read:orders:o}} USING (payload)
             JOIN {{read:subscribers:s}} ON s.user_id = o.user_id
             WHERE s.utm_id = ? AND p.refunded_at IS NULL',
            [$id],
        );
        $webSales = (int) $this->query(
            "SELECT COUNT(*) FROM {{read:external_orders:o}} JOIN {{read:subscribers:s}} ON s.user_id = o.claimed_by
             WHERE s.utm_id = ? AND o.state = 'paid' AND o.provider <> 'test'",
            [$id],
        )->fetchColumn();

        $botLink = "utm_{$link['code']}";
        try {
            $username = ($this->api)('getMe')['username'] ?? '';
            if ($username !== '') {
                $botLink = "https://t.me/{$username}?start=utm_{$link['code']}";
            }
        } catch (TelegramError) {
        }
        $target = $link['course_id'] ? "курс #{$link['course_id']}" : 'главное меню';
        $totalOrders = (int) $starsSales['count'] + $webSales;

        $text = "🏷 {$link['name']}\n"
            ."Цель: {$target}\n"
            ."Ссылка: {$botLink}\n\n"
            ."Переходы: {$link['clicks']}\n"
            ."Уникальные пользователи: {$visits['unique_users']}\n"
            ."Новые подписчики: {$visits['new_users']}\n"
            ."Записи на курсы: {$enrollments}\n"
            ."Оплаченные покупки: {$totalOrders}"
            .($starsSales['total'] ? " ({$starsSales['total']} ⭐)" : '');

        $this->send($user, $text, [
            [$this->button('🗑 Удалить метку', "cb_utm_del:{$id}")],
            [$this->button('← К UTM-меткам', 'cb_utm:0')],
        ]);
    }

    private function deleteUtmLink(int $user, int $id): void
    {
        $this->transaction(function () use ($id): void {
            $this->query('UPDATE goodman_subscribers SET utm_id = NULL WHERE {{store}} = store_id AND utm_id = ?', [$id]);
            $this->query('DELETE FROM goodman_utm_visits WHERE {{store}} = store_id AND utm_id = ?', [$id]);
            $this->query('DELETE FROM goodman_utm_links WHERE {{store}} = store_id AND id = ?', [$id]);
        });
        $this->utmList($user, 0);
    }

    private function referralStub(int $user): void
    {
        $this->saveSession($user, null);
        $this->send($user, "👥 Реферальная программа\n\nРаздел находится в разработке (заглушка). Здесь появится управление реферальными вознаграждениями и выгрузка статистики.", [
            [$this->button('← Назад', 'cb_menu')],
        ]);
    }

    private function chatBotComingSoon(int $user, string $title): void
    {
        $this->saveSession($user, null);
        $this->send($user, "{$title}\n\nРаздел готовится к запуску в следующем обновлении.", [
            [$this->button('← Назад', 'cb_menu')],
        ]);
    }
}
