<?php

declare(strict_types=1);

namespace App\Services\Goodman\Bot;

use App\Services\Goodman\GoodmanConfig;
use App\Services\Goodman\GoodmanLocale;

trait CourseAdministration
{
    private const SETTINGS = [
        'default_language' => '🌐 Язык по умолчанию',
        'ask_language' => '🗣️ Выбор языка при запуске',
        'support' => '🤝 Контакт поддержки',
        'terms' => '📄 Адрес условий покупки',
    ];

    private function adminAction(int $user, string $action, int $id, string $argument): void
    {
        if (! in_array($user, $this->admins, true)) {
            return;
        }

        if (in_array($action, ['edit_lessons', 'sales', 'automation', 'ext_orders'], true)) {
            if (preg_match('/^([0-9]{1,18})\.([0-9]{1,7})$/D', $argument, $matches)) {
                $course = (int) $matches[1];
                $page = (int) $matches[2];
                if ($action === 'edit_lessons') {
                    $this->adminLessons($user, $course, $page);
                } elseif ($action === 'sales') {
                    $this->sales($user, $course, $page);
                } elseif ($action === 'ext_orders') {
                    $this->externalOrders($user, $course, $page);
                } else {
                    $this->automations($user, $course, $page);
                }
            }

            return;
        }

        match ($action) {
            'admin' => $this->adminList($user, min($id, 1_000_000)),
            'new_course' => $this->beginCourse($user, null),
            'admin_course' => $this->adminCourse($user, $id),
            'edit_course' => $this->beginCourse($user, $this->getCourse($id) ?? []),
            'new_lesson' => $this->beginLesson($user, $id, null),
            'edit_lesson' => $this->editLesson($user, $id),
            'publish', 'hide' => $this->publish($user, $id, $action === 'publish'),
            'share' => $this->share($user, $id),
            'refund_info', 'refund_confirm' => $this->refund($user, $id, $action === 'refund_confirm'),
            'settings' => $this->botSettings($user),
            'new_rule' => $this->newRule($user, $id),
            'rule_info' => $this->ruleInfo($user, $id),
            'rule_on', 'rule_off' => $this->toggleRule($user, $id, $action === 'rule_on'),
            'broadcast' => $this->broadcasts($user, min($id, 1_000_000)),
            'broadcast_send' => $this->confirmBroadcast($user, $argument),
            'broadcast_info', 'broadcast_stop' => $this->broadcastInfo($user, $id, $action === 'broadcast_stop'),
            'support_team' => $this->supportTeam($user, min($id, 1_000_000)),
            'support_add' => $this->beginSupportAgent($user),
            'support_remove' => $this->removeSupportAgent($user, $id),
            'ext_cfg' => $this->checkoutSettings($user),
            'ext_cat' => $this->checkoutCategory($user, $argument),
            'ext_stars' => $this->checkoutStars($user),
            'ext_stars_toggle' => $this->toggleStars($user, $argument),
            'ext_test_reset' => $this->resetTestAccess($user),
            'ext_detail' => $this->checkoutProvider($user, $argument),
            'ext_connect' => $this->beginCheckoutCredentials($user, $argument),
            'ext_toggle' => $this->toggleCheckoutProvider($user, $argument),
            'ext_course' => $this->externalCourse($user, $id),
            'ext_price' => $this->beginExternalPrice($user, $id),
            'ext_currency' => $this->chooseExternalCurrency($user, $argument),
            'ext_product' => $this->beginExternalProduct($user, $argument),
            'ext_order', 'ext_revoke', 'ext_confirm', 'ext_manual_ok', 'ext_manual_no', 'ext_manual_paid', 'ext_manual_reject' => $this->externalOrder($user, $id, $action),
            'cb_menu' => $this->chatBotMenu($user),
            'cb_bots' => $this->chatBotsMenu($user),
            'cb_lang' => $this->languageSettingsMenu($user),
            'cb_lang_set' => $this->selectSellingLanguage($user, $argument),
            'cb_lang_ask' => $this->toggleAskLanguage($user, $argument),
            'cb_tz' => $this->timezoneMenu($user),
            'cb_tz_set' => $this->selectTimezone($user, $argument),
            'cb_tz_input' => $this->beginTimezoneInput($user),
            'cb_msgs' => $this->botMessagesMenu($user, $argument),
            'cb_msg_slot' => $this->botMessageSlotCard($user, $argument),
            'cb_msg_edit' => $this->beginCustomMessage($user, $argument),
            'cb_msg_reset' => $this->resetBotMessage($user, $argument),
            'cb_msg_del_media' => $this->deleteBotMessageMedia($user, $argument),
            'cb_msg_preview' => $this->previewBotMessage($user, $argument),
            'cb_utm' => $this->utmList($user, min($id, 1_000_000)),
            'cb_utm_new' => $this->beginUtmCreate($user),
            'cb_utm_target' => $this->selectUtmTarget($user, $id),
            'cb_utm_info' => $this->utmInfo($user, $id),
            'cb_utm_del' => $this->deleteUtmLink($user, $id),
            'cb_protect' => $this->protectContentMenu($user),
            'cb_protect_toggle' => $this->toggleProtectContent($user, $argument),
            'cb_sub' => $this->requiredSubscriptionMenu($user),
            'cb_sub_toggle' => $this->toggleRequiredSubscription($user, $argument),
            'cb_sub_add' => $this->beginAddRequiredChat($user),
            'cb_sub_del' => $this->deleteRequiredChat($user, $argument),
            'cb_ref' => $this->referralStub($user),
            'cb_forms' => $this->formsList($user, min($id, 1_000_000)),
            'cb_form_new' => $this->beginFormCreate($user),
            'cb_form_info' => $this->formInfo($user, $id),
            'cb_form_q_text' => $this->beginFormQuestion($user, $id, 'text'),
            'cb_form_q_choice' => $this->beginFormQuestion($user, $id, 'choice'),
            'cb_form_stats' => $this->formStats($user, $argument),
            'cb_form_toggle' => $this->toggleForm($user, $id),
            'cb_form_del' => $this->deleteForm($user, $id),
            'cb_gift' => $this->giftSettingsMenu($user),
            'cb_gift_toggle' => $this->toggleGifts($user, $argument),
            'cb_donate' => $this->donateSettingsMenu($user),
            'cb_donate_toggle' => $this->toggleDonations($user, $argument),
            'cb_donate_amounts' => $this->beginDonateAmounts($user),
            'cb_promo' => $this->promoList($user, min($id, 1_000_000)),
            'cb_promo_new' => $this->beginPromoCreate($user),
            'cb_promo_target' => $this->selectPromoTarget($user, $id),
            'cb_promo_info' => $this->promoInfo($user, $id),
            'cb_promo_toggle' => $this->togglePromo($user, $id),
            'cb_promo_del' => $this->deletePromo($user, $id),
            default => null,
        };
    }

    private function adminList(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = GoodmanConfig::PAGE + 1;
        $courses = $this->query('SELECT * FROM {{read:courses}} ORDER BY id DESC LIMIT ? OFFSET ?', [$limit, $page * GoodmanConfig::PAGE])->fetchAll();
        $buttons = [[$this->button('➕ Создать курс', 'new_course')],
            [$this->button('🤖 Чат-бот', 'cb_menu'), $this->button('💳 Платёжные системы', 'ext_cfg')],
            [$this->button('⚡ Автоматизация', 'automation:0.0'), $this->button('👥 Команда поддержки', 'support_team:0')]];
        if ($this->control === null) {
            $buttons[] = [$this->button('📥 Входящие обращения', 'support_inbox:0')];
        }
        foreach (array_slice($courses, 0, GoodmanConfig::PAGE) as $course) {
            $prefix = $course['published'] ? '● ' : '○ ';
            $buttons[] = [$this->button($prefix.$course['title'], "admin_course:{$course['id']}")];
        }
        if ($this->project !== null) {
            $buttons[] = [$this->button('🔌 Отключить проект', 'disconnect')];
        }
        $this->send($user, 'Кабинет автора',
            $this->pages($user, $buttons, 'admin:', $page, count($courses) === $limit, [$this->button('🏠 Главная', 'menu')]));
    }

    private function adminCourse(int $user, int $id): void
    {
        $this->saveSession($user, null);
        $course = $this->getCourse($id);
        if (! $course) {
            $this->adminList($user, 0);

            return;
        }
        $lessons = $this->row('SELECT COUNT(*) AS count FROM {{read:lessons}} WHERE course_id = ?', [$id])['count'];
        $students = $this->row('SELECT COUNT(*) AS count FROM {{read:active_access}} WHERE course_id = ?', [$id])['count'];
        $status = $course['published'] ? 'Запись открыта' : 'Запись закрыта';
        $price = $course['stars'] ? "{$course['stars']} ⭐" : 'бесплатно';
        $text = "{$course['title']}\nКурс #{$id} · {$status}\nЦена — {$price}\nСрок доступа — "
            .$this->duration($course['days'])."\nУроков — {$lessons}\nУчеников с доступом — {$students}";
        $buttons = [
            [$this->button('➕ Добавить урок', "new_lesson:{$id}"), $this->button('✏️ Редактировать уроки', "edit_lessons:{$id}.0")],
            [$this->button('⚙️ Настройки курса', "edit_course:{$id}"), $this->button('💰 Платежи', "sales:{$id}.0")],
            [$this->button('⚡ Действия курса', "automation:{$id}.0")],
            $course['published']
                ? [$this->button('🔗 Ссылка на курс', "share:{$id}"), $this->button('🔒 Закрыть запись', "hide:{$id}")]
                : [$this->button('🚀 Опубликовать', "publish:{$id}")],
            [$this->button('⚙️ Кабинет автора', 'admin:0')],
        ];
        if ($this->checkout !== null) {
            array_splice($buttons, 3, 0, [[$this->button('🌐 Веб-продажи', "ext_course:{$id}")]]);
        }
        $this->send($user, $text, $buttons);
    }

    private function adminLessons(int $user, int $id, int $page): void
    {
        $this->saveSession($user, null);
        $limit = GoodmanConfig::PAGE + 1;
        $lessons = $this->query(
            'SELECT * FROM {{read:lessons}} WHERE course_id = ? ORDER BY delay_days, id LIMIT ? OFFSET ?',
            [$id, $limit, $page * GoodmanConfig::PAGE],
        )->fetchAll();
        $buttons = [];
        foreach (array_slice($lessons, 0, GoodmanConfig::PAGE) as $lesson) {
            $buttons[] = [$this->button("День {$lesson['delay_days']} · {$lesson['title']}", "edit_lesson:{$lesson['id']}")];
        }
        $this->send($user, $lessons ? 'Выберите урок для редактирования.' : 'На этой странице нет уроков.',
            $this->pages($user, $buttons, "edit_lessons:{$id}.", $page, count($lessons) === $limit, [$this->button('← К курсу', "admin_course:{$id}")]));
    }

    private function publish(int $user, int $id, bool $published): void
    {
        $course = $this->getCourse($id);
        if (! $course) {
            $this->adminList($user, 0);

            return;
        }
        if ($published) {
            if (! $this->row('SELECT id FROM {{read:lessons}} WHERE course_id = ? LIMIT 1', [$id])) {
                $this->send($user, 'Добавьте хотя бы один урок перед публикацией.', [
                    [$this->button('➕ Добавить урок', "new_lesson:{$id}")],
                    [$this->button('← К курсу', "admin_course:{$id}")],
                ]);

                return;
            }
            if ($course['stars'] && ! $this->paymentsEnabled()) {
                if (! $this->starsEnabledSetting()) {
                    $this->send($user, 'Telegram Stars выключены. Включите их в разделе «Платёжные системы» или укажите цену 0 ⭐.', [
                        [$this->button('Telegram Stars ⭐', 'ext_stars')],
                        [$this->button('← К курсу', "admin_course:{$id}")],
                    ]);
                } else {
                    $this->send($user, 'Для продаж укажите ссылку на условия покупки и настройте поддержку.', [
                        [$this->button('⚙️ Настройки бота', 'settings')],
                        [$this->button('← К курсу', "admin_course:{$id}")],
                    ]);
                }

                return;
            }
        }
        $this->query('UPDATE goodman_courses SET published = ? WHERE {{store}} = store_id AND id = ?', [(int) $published, $id]);
        $this->adminCourse($user, $id);
    }

    private function share(int $user, int $id): void
    {
        $course = $this->getCourse($id);
        if (! $course || ! $course['published']) {
            $this->adminCourse($user, $id);

            return;
        }
        $me = ($this->api)('getMe');
        $this->send($user, "Ссылка для записи на курс:\nhttps://t.me/{$me['username']}?start=course_{$id}", [
            [$this->button('← К курсу', "admin_course:{$id}")],
        ]);
    }

    private function botSettings(int $user): void
    {
        $this->saveSession($user, null);
        $buttons = [];
        foreach ($this->botSettingLabels() as $name => $label) {
            $buttons[] = [$this->button($label, "welcome_setting:{$name}")];
        }
        $buttons[] = [$this->button('⚙️ Кабинет автора', 'admin:0')];
        $this->send($user, 'Настройки бота', $buttons);
    }

    private function botSettingLabels(): array
    {
        $labels = [];
        foreach (GoodmanLocale::NAMES as $locale => $name) {
            $labels['welcome_'.$locale] = '👋 Приветствие · '.$name;
        }

        return $labels + self::SETTINGS;
    }

    private function beginSetting(int $user, string $name): void
    {
        $labels = $this->botSettingLabels();
        if (! in_array($user, $this->admins, true) || ! isset($labels[$name])) {
            return;
        }
        $prompt = match ($name) {
            'default_language' => 'Введите код языка: '.implode(', ', array_keys(GoodmanLocale::NAMES)).'.',
            'ask_language' => 'Введите 1, чтобы спрашивать язык при первом запуске, или 0 для языка по умолчанию.',
            'support' => 'Отправьте @username поддержки. Для удаления отправьте один дефис.',
            'terms' => 'Отправьте HTTPS-ссылку на условия покупки. Для удаления отправьте один дефис.',
            default => 'Отправьте приветствие текстом. Для удаления отправьте один дефис.',
        };
        $this->saveSession($user, ['type' => 'setting', 'name' => $name]);
        $this->send($user, $labels[$name]."\n".$prompt, [[$this->button('❌ Отмена', 'settings')]]);
    }

    private function settingInput(int $user, string $name, string $value): void
    {
        $value = $value === '-' ? '' : $value;
        if ($name === 'support') {
            $value = ltrim($value, '@');
        }
        $valid = match ($name) {
            'default_language' => GoodmanLocale::supports($value),
            'ask_language' => in_array($value, ['0', '1'], true),
            'support' => $value === '' || preg_match('/^[A-Za-z0-9_]{4,32}$/D', $value),
            'terms' => $value === '' || GoodmanConfig::https($value),
            default => mb_strlen($value) <= 4096,
        };
        if (! $valid) {
            $this->send($user, 'Проверьте формат и попробуйте ещё раз.');

            return;
        }
        $this->setSetting($name, $value);
        $this->botSettings($user);
    }

    private function saveSession(int $user, ?array $data): void
    {
        if ($data === null) {
            $this->query('DELETE FROM goodman_admin_sessions WHERE {{store}} = store_id AND user_id = ?', [$user]);

            return;
        }
        $this->query(
            'INSERT INTO goodman_admin_sessions (store_id, user_id, data) VALUES ({{store}}, ?, ?) ON CONFLICT(store_id, user_id) DO UPDATE SET data = excluded.data',
            [$user, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );
    }

    private function beginCourse(int $user, ?array $course): void
    {
        if ($course === []) {
            $this->adminList($user, 0);

            return;
        }
        $this->prompt($user, ['type' => 'course', 'id' => $course['id'] ?? 0, 'step' => 'title'], 'Название курса, от 1 до 40 символов.');
    }

    private function editLesson(int $user, int $id): void
    {
        $lesson = $this->row('SELECT * FROM {{read:lessons}} WHERE id = ?', [$id]);
        if ($lesson) {
            $this->beginLesson($user, $lesson['course_id'], $lesson);
        }
    }

    private function beginLesson(int $user, int $course, ?array $lesson): void
    {
        if (! $this->getCourse($course)) {
            $this->adminList($user, 0);

            return;
        }
        $this->prompt($user, [
            'type' => 'lesson', 'id' => $lesson['id'] ?? 0, 'course' => $course, 'step' => 'title',
        ], 'Название урока, от 1 до 40 символов.');
    }

    private function prompt(int $user, array $session, string $text): void
    {
        $this->saveSession($user, $session);
        $course = $session['course'] ?? $session['id'];
        $action = $course ? "admin_course:{$course}" : 'admin:0';
        $this->send($user, $text, [[$this->button('❌ Отмена', $action)]]);
    }

    private function advance(int $user, array $session, array $values, string $next, string $text): void
    {
        $this->prompt($user, array_replace($session, $values, ['step' => $next]), $text);
    }

    private function adminInput(int $user, array $message, array $session, ?array $content = null): void
    {
        $text = trim($message['text'] ?? '');
        if ($session['type'] === 'support_agent') {
            $this->saveSupportAgent($user, $text);

            return;
        }
        if ($session['type'] === 'checkout_credentials') {
            $this->saveCheckoutCredentials($user, $session, $text, $message['message_id'] ?? null);

            return;
        }
        if ($session['type'] === 'checkout_price') {
            $this->saveExternalPrice($user, $session['course'], $text, $session['currency'] ?? 'USD');

            return;
        }
        if ($session['type'] === 'checkout_product') {
            $this->saveExternalProduct($user, $session, $text);

            return;
        }
        if ($session['type'] === 'setting') {
            $this->settingInput($user, $session['name'], $text);

            return;
        }
        if ($session['type'] === 'rule') {
            $this->ruleInput($user, $session, $text);

            return;
        }
        if ($session['type'] === 'broadcast') {
            $this->broadcastInput($user, $session, $text);

            return;
        }
        if ($session['type'] === 'timezone') {
            $this->saveTimezoneInput($user, $text);

            return;
        }
        if ($session['type'] === 'custom_msg') {
            $this->saveCustomMessage($user, $session, $message, $content);

            return;
        }
        if ($session['type'] === 'required_chat') {
            $this->saveRequiredChat($user, $text);

            return;
        }
        if ($session['type'] === 'utm') {
            $this->utmInput($user, $session, $text);

            return;
        }
        if ($session['type'] === 'promo') {
            $this->promoInput($user, $session, $text);

            return;
        }
        if ($session['type'] === 'donate_amounts') {
            $this->saveDonateAmounts($user, $text);

            return;
        }
        if ($session['type'] === 'form_create') {
            $this->saveNewForm($user, $text);

            return;
        }
        if ($session['type'] === 'form_question') {
            $this->formQuestionInput($user, $session, $text);

            return;
        }
        $isCourse = $session['type'] === 'course';
        if ($session['step'] === 'title') {
            if ($text === '' || mb_strlen($text) > 40 || str_contains($text, "\n")) {
                $this->send($user, 'Введите название одной строкой, до 40 символов.');

                return;
            }
            if ($isCourse) {
                $this->advance($user, $session, ['title' => $text], 'description', 'Отправьте описание курса, до 1500 символов.');
            } else {
                $this->advance($user, $session, ['title' => $text], 'delay', 'Через сколько полных дней после записи откроется урок? Введите 0 для доступа сразу.');
            }

            return;
        }

        if ($isCourse) {
            $this->courseInput($user, $session, $text);

            return;
        }
        if ($session['step'] === 'delay') {
            if (! ctype_digit($text) || (int) $text > 365) {
                $this->send($user, 'Введите целое число от 0 до 365.');

                return;
            }
            $course = $this->getCourse($session['course']);
            if ($course['days'] && (int) $text >= $course['days']) {
                $this->send($user, "Урок должен открыться до конца доступа ({$course['days']} дн.). Введите меньшую задержку.");

                return;
            }
            $this->advance($user, $session, ['delay' => (int) $text], 'content',
                'Отправьте материал одним сообщением: текст, фото, видео, аудио, голосовое, видеосообщение, анимацию или документ.');

            return;
        }

        $content ??= $this->lessonContent($message);
        if ($content === null) {
            $this->send($user, 'Отправьте материал урока в одном из указанных форматов.');

            return;
        }
        $course = $this->getCourse($session['course']);
        if ($course['days'] && $session['delay'] >= $course['days']) {
            $this->advance($user, $session, [], 'delay',
                'Срок доступа изменился. Введите задержку в днях, чтобы урок открылся до конца доступа.');

            return;
        }

        $fields = [$session['title'], $session['delay'], ...$content];
        if ($session['id']) {
            $this->query('UPDATE goodman_lessons SET title = ?, delay_days = ?, kind = ?, file_id = ?, body = ? WHERE {{store}} = store_id AND id = ?',
                [...$fields, $session['id']]);
        } else {
            $this->query('INSERT INTO goodman_lessons (store_id, id, title, delay_days, kind, file_id, body, course_id) VALUES ({{store}}, {{next:lessons}}, ?, ?, ?, ?, ?, ?)',
                [...$fields, $session['course']]);
        }
        $this->adminCourse($user, $session['course']);
    }

    private function courseInput(int $user, array $session, string $text): void
    {
        if ($session['step'] === 'description') {
            if ($text === '' || mb_strlen($text) > 1500) {
                $this->send($user, 'Введите непустое описание до 1500 символов.');

                return;
            }
            $this->advance($user, $session, ['description' => $text], 'price', 'Введите цену в Telegram Stars целым числом. Для бесплатного курса введите 0.');

            return;
        }
        if ($session['step'] === 'price') {
            $price = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
            if ($price === false) {
                $this->send($user, 'Введите неотрицательное целое число.');

                return;
            }
            $this->advance($user, $session, ['stars' => $price], 'days',
                'На сколько дней выдавать доступ? Введите 0 для бессрочного доступа.');

            return;
        }

        if (! ctype_digit($text) || (int) $text > 3650) {
            $this->send($user, 'Введите целое число от 0 до 3650.');

            return;
        }
        $days = (int) $text;
        $id = $session['id'];
        if ($id && $days && $this->row('SELECT id FROM {{read:lessons}} WHERE course_id = ? AND delay_days >= ? LIMIT 1', [$id, $days])) {
            $this->send($user, 'При таком сроке часть уроков не успеет открыться. Введите больший срок или 0.');

            return;
        }
        $fields = [$session['title'], $session['description'], $session['stars'], $days];
        if ($id) {
            $this->query('UPDATE goodman_courses SET title = ?, description = ?, stars = ?, days = ? WHERE {{store}} = store_id AND id = ?', [...$fields, $id]);
        } else {
            $this->query('INSERT INTO goodman_courses (store_id, id, title, description, stars, days) VALUES ({{store}}, {{next:courses}}, ?, ?, ?, ?)', $fields);
            $id = (int) $this->database->lastInsertId();
        }
        $this->adminCourse($user, $id);
    }

    private function lessonContent(array $message): ?array
    {
        if (isset($message['text']) && trim($message['text']) !== '') {
            return ['text', null, $message['text']];
        }
        if (! empty($message['photo'])) {
            return ['photo', end($message['photo'])['file_id'], $message['caption'] ?? ''];
        }
        foreach (['animation', 'video', 'audio', 'voice', 'document', 'video_note'] as $kind) {
            if (isset($message[$kind]['file_id'])) {
                return [$kind, $message[$kind]['file_id'], $message['caption'] ?? ''];
            }
        }

        return null;
    }
}
