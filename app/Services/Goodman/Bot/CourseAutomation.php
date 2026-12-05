<?php

declare(strict_types=1);

namespace App\Services\Goodman\Bot;

use App\Services\Goodman\GoodmanConfig;
use App\Services\Goodman\GoodmanLocale;
use App\Services\Goodman\Telegram\TelegramError;
use PDO;

trait CourseAutomation
{
    private const ACTIONS = [
        'message' => '✉️ Сообщение', 'link' => '🔗 Кнопка со ссылкой', 'course' => '🎓 Кнопка курса',
        'tag' => '🏷 Присвоить тег', 'invite' => '👥 Пригласить в канал или группу',
        'form' => '🪪 Запустить форму / опрос',
    ];

    private const EVENTS = [
        'start' => '👋 Первый /start',
        'enroll' => '✨ Бесплатная запись',
        'purchase' => '💳 Успешная оплата',
        'refund' => '↩️ Возврат',
        'expired' => '⏳ Окончание доступа',
    ];

    private function automations(int $user, int $course, int $page): void
    {
        $this->saveSession($user, null);
        $limit = GoodmanConfig::PAGE + 1;
        $rules = $this->query(
            "SELECT * FROM {{read:automation_rules}} WHERE course_id = ? AND event <> 'broadcast' ORDER BY id DESC LIMIT ? OFFSET ?",
            [$course, $limit, $page * GoodmanConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button('➕ Добавить действие', "new_rule:{$course}")]];
        foreach (array_slice($rules, 0, GoodmanConfig::PAGE) as $rule) {
            $status = $rule['enabled'] ? '●' : '○';
            $buttons[] = [$this->button($status.' '.self::EVENTS[$rule['event']].' · '.self::ACTIONS[$rule['kind']], "rule_info:{$rule['id']}")];
        }
        $back = $course ? $this->button('← К курсу', "admin_course:{$course}") : $this->button('⚙️ Кабинет автора', 'admin:0');
        $this->send($user, $course ? 'Действия курса' : 'Действия для всего бота', $this->pages(
            $user, $buttons, "automation:{$course}.", $page, count($rules) === $limit, [$back],
        ));
    }

    private function newRule(int $user, int $course): void
    {
        if ($course && ! $this->getCourse($course)) {
            return;
        }
        $this->saveSession($user, ['type' => 'rule', 'step' => 'event', 'course' => $course]);
        $buttons = [];
        foreach (self::EVENTS as $event => $label) {
            if ($event !== 'start' || $course === 0) {
                $buttons[] = [$this->button($label, "rule_event:{$event}")];
            }
        }
        $buttons[] = [$this->button('❌ Отмена', "automation:{$course}.0")];
        $this->send($user, 'При каком событии запустить действие?', $buttons);
    }

    private function ruleSession(int $user, string $step): ?array
    {
        if (! in_array($user, $this->admins, true)) {
            return null;
        }
        $row = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);
        $session = $row ? json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR) : null;

        return ($session['type'] ?? '') === 'rule' && $session['step'] === $step ? $session : null;
    }

    private function beginRule(int $user, string $event): void
    {
        $session = $this->ruleSession($user, 'event');
        if (! $session || ! isset(self::EVENTS[$event]) || ($event === 'start' && $session['course'])) {
            return;
        }
        $this->saveSession($user, [...$session, 'step' => 'delay', 'event' => $event]);
        $this->send($user, 'Введите задержку после события в минутах. 0 — в ближайший запуск планировщика, 1440 — через сутки.', [
            [$this->button('❌ Отмена', "automation:{$session['course']}.0")],
        ]);
    }

    private function ruleChoice(int $user, string $value): void
    {
        if (($session = $this->ruleSession($user, 'kind')) && isset(self::ACTIONS[$value])) {
            if ($value === 'invite' && ! in_array($session['event'], ['purchase', 'enroll'], true)) {
                return;
            }
            $prompt = match ($value) {
                'link' => 'Отправьте HTTPS-ссылку первой строкой. На следующих строках можно добавить текст.',
                'course' => 'Отправьте числовой ID курса. Он указан в его настройках.',
                'form' => 'Отправьте числовой ID формы из раздела «Чат-бот» → «Формы».',
                'tag' => 'Отправьте название тега, например «покупатель».',
                'invite' => 'Отправьте числовой ID канала или группы, либо @username. Добавьте бота проекта администратором с правами приглашать и исключать пользователей.',
                default => 'Отправьте текст сообщения.',
            };
            $this->saveSession($user, [...$session, 'step' => 'value', 'kind' => $value]);
            $this->send($user, $prompt);

            return;
        }
        if (($session = $this->ruleSession($user, 'locale')) && ($value === '*' || GoodmanLocale::supports($value))) {
            $this->transaction(function () use ($session, $user, $value): void {
                $this->query(
                    'INSERT INTO goodman_automation_rules (store_id, id, event, course_id, delay_minutes, kind, value, locale) VALUES ({{store}}, {{next:automation_rules}}, ?, ?, ?, ?, ?, ?)',
                    [$session['event'], $session['course'], $session['delay'], $session['kind'], $session['value'], $value],
                );
                $this->saveSession($user, null);
            });
            $this->automations($user, $session['course'], 0);
        }
    }

    private function ruleInput(int $user, array $session, string $text): void
    {
        if ($session['step'] === 'delay') {
            if (! ctype_digit($text) || (int) $text > 525600) {
                $this->send($user, 'Введите число от 0 до 525600 минут.');

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'kind', 'delay' => (int) $text]);
            $buttons = [];
            foreach (self::ACTIONS as $action => $label) {
                if ($action !== 'invite' || in_array($session['event'], ['purchase', 'enroll'], true)) {
                    $buttons[] = [$this->button($label, "rule_step:{$action}")];
                }
            }
            $this->send($user, 'Что сделать?', $buttons);

            return;
        }
        if ($session['step'] !== 'value') {
            $this->send($user, 'Выберите вариант кнопкой под последним сообщением.');

            return;
        }

        if ($session['kind'] === 'invite') {
            $text = $this->validateChat($text);
        }
        $valid = $text !== '' && match ($session['kind']) {
            'link' => GoodmanConfig::https(trim(explode("\n", $text, 2)[0])) && mb_strlen($text) <= 4096,
            'course' => ctype_digit($text) && $this->getCourse((int) $text) !== null,
            'form' => ctype_digit($text) && $this->row('SELECT 1 FROM {{read:forms}} WHERE id = ?', [(int) $text]) !== null,
            'tag' => mb_strlen($text) <= 64,
            default => mb_strlen($text) <= 4096,
        };
        if (! $valid) {
            $this->send($user, 'Проверьте значение, формат и права бота. Затем попробуйте ещё раз.');

            return;
        }
        $this->saveSession($user, [...$session, 'step' => 'locale', 'value' => $text]);
        $this->send($user, 'Для пользователей на каком языке выполнить действие?', [
            [$this->button('🌐 Все', 'rule_step:*')],
            ...$this->languageButtons('rule_step:'),
            [$this->button('❌ Отмена', "automation:{$session['course']}.0")],
        ]);
    }

    private function ruleInfo(int $user, int $id): void
    {
        $rule = $this->row('SELECT * FROM {{read:automation_rules}} WHERE id = ?', [$id]);
        if (! $rule) {
            return;
        }
        $event = self::EVENTS[$rule['event']];
        $action = self::ACTIONS[$rule['kind']];
        $value = mb_strimwidth($rule['value'], 0, 1500, '…');
        $locale = $rule['locale'] === '*' ? 'все' : $rule['locale'];
        $this->send($user, "{$event}\n{$action} · через {$rule['delay_minutes']} мин.\nЯзык — {$locale}\n\n{$value}", [
            [$rule['enabled'] ? $this->button('🔴 Выключить', "rule_off:{$id}") : $this->button('🟢 Включить', "rule_on:{$id}")],
            [$this->button('← К действиям', "automation:{$rule['course_id']}.0")],
        ]);
    }

    private function toggleRule(int $user, int $id, bool $enabled): void
    {
        $this->query('UPDATE goodman_automation_rules SET enabled = ? WHERE {{store}} = store_id AND id = ?', [(int) $enabled, $id]);
        $this->ruleInfo($user, $id);
    }

    private function broadcasts(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = GoodmanConfig::PAGE + 1;
        $rules = $this->query(
            "SELECT * FROM {{read:automation_rules}} WHERE event = 'broadcast' ORDER BY id DESC LIMIT ? OFFSET ?",
            [$limit, $page * GoodmanConfig::PAGE],
        )->fetchAll();
        $buttons = [
            [$this->button('👥 Всем', 'broadcast_scope:all'), $this->button('🌐 По языку', 'broadcast_scope:lang')],
            [$this->button('🏷 По тегу', 'broadcast_scope:tag'), $this->button('🎓 Ученикам курса', 'broadcast_scope:course')],
        ];
        foreach (array_slice($rules, 0, GoodmanConfig::PAGE) as $rule) {
            $title = mb_strimwidth(preg_replace('/\s+/', ' ', $rule['value']), 0, 35, '…');
            $buttons[] = [$this->button("#{$rule['id']} · {$title}", "broadcast_info:{$rule['id']}")];
        }
        $this->send($user, 'Рассылки. Выберите аудиторию или откройте историю отправок.',
            $this->pages($user, $buttons, 'broadcast:', $page, count($rules) === $limit, [$this->button('⚙️ Кабинет автора', 'admin:0')]));
    }

    private function beginBroadcast(int $user, string $scope): void
    {
        if (! in_array($user, $this->admins, true) || ! in_array($scope, ['all', 'lang', 'tag', 'course'], true)) {
            return;
        }
        $step = $scope === 'all' ? 'text' : 'filter';
        $this->saveSession($user, ['type' => 'broadcast', 'scope' => $scope, 'step' => $step, 'filter' => '']);
        $prompt = match ($scope) {
            'lang' => 'Введите код языка: '.implode(', ', array_keys(GoodmanLocale::NAMES)).'.',
            'tag' => 'Введите тег получателей.',
            'course' => 'Введите числовой ID курса. Рассылка пойдёт ученикам с активным доступом.',
            default => 'Отправьте текст рассылки.',
        };
        $this->send($user, $prompt, [[$this->button('❌ Отмена', 'broadcast:0')]]);
    }

    private function broadcastInput(int $user, array $session, string $text): void
    {
        if ($session['step'] === 'filter') {
            $valid = match ($session['scope']) {
                'lang' => GoodmanLocale::supports($text),
                'course' => ctype_digit($text) && $this->getCourse((int) $text) !== null,
                default => $text !== '' && mb_strlen($text) <= 64,
            };
            if (! $valid) {
                $this->send($user, 'Проверьте фильтр получателей и попробуйте ещё раз.');

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'text', 'filter' => $text]);
            $this->send($user, 'Отправьте текст рассылки.', [[$this->button('❌ Отмена', 'broadcast:0')]]);

            return;
        }
        if ($session['step'] !== 'text') {
            $this->send($user, 'Подтвердите или отмените рассылку кнопкой.');

            return;
        }
        if ($text === '' || mb_strlen($text) > 4096) {
            $this->send($user, 'Отправьте непустой текст до 4096 символов.');

            return;
        }
        [$audience, $params] = $this->broadcastAudience($session['scope'], $session['filter']);
        $count = $this->query("SELECT COUNT(*) FROM ({$audience}) recipients", $params)->fetchColumn();
        $nonce = bin2hex(random_bytes(8));
        $this->saveSession($user, [...$session, 'step' => 'confirm', 'value' => $text, 'nonce' => $nonce]);
        $preview = mb_strimwidth($text, 0, 2400, '…');
        $this->send($user, "Получателей сейчас — {$count}.\n\n{$preview}", [
            [$this->button('📤 Поставить в очередь', "broadcast_send:{$nonce}")],
            [$this->button('❌ Отмена', 'broadcast:0')],
        ]);
    }

    private function broadcastAudience(string $scope, string $filter): array
    {
        $sql = 'SELECT DISTINCT s.user_id FROM {{read:subscribers:s}} WHERE s.started_at IS NOT NULL AND NOT EXISTS
            (SELECT 1 FROM {{read:muted_users:m}} WHERE m.user_id = s.user_id)';

        return match ($scope) {
            'lang' => [$sql.' AND s.lang = ?', [$filter]],
            'tag' => [$sql.' AND EXISTS (SELECT 1 FROM {{read:subscriber_tags:t}} WHERE t.user_id = s.user_id AND t.tag = ?)', [$filter]],
            'course' => [$sql.' AND EXISTS (SELECT 1 FROM {{read:active_access:a}} WHERE a.user_id = s.user_id AND a.course_id = ?)', [(int) $filter]],
            default => [$sql, []],
        };
    }

    private function confirmBroadcast(int $user, string $nonce): void
    {
        $data = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);
        $session = $data ? json_decode($data['data'], true, flags: JSON_THROW_ON_ERROR) : [];
        if (($session['type'] ?? '') !== 'broadcast' || ($session['step'] ?? '') !== 'confirm'
            || ! hash_equals($session['nonce'], $nonce)) {
            return;
        }
        $id = $this->transaction(function () use ($user, $session): int {
            $this->query(
                "INSERT INTO goodman_automation_rules (store_id, id, event, course_id, delay_minutes, kind, value) VALUES ({{store}}, {{next:automation_rules}}, 'broadcast', 0, 0, 'message', ?)",
                [$session['value']],
            );
            $id = (int) $this->database->lastInsertId();
            [$audience, $params] = $this->broadcastAudience($session['scope'], $session['filter']);
            $this->query(
                "INSERT INTO goodman_automation_jobs (store_id, id, rule_id, event_key, user_id, course_id, kind, value, locale, due_at)
                 SELECT {{store}}, {{next:automation_jobs}} - 1 + ROW_NUMBER() OVER (), ?, ?, user_id, 0, 'message', ?, '*', ? FROM ({$audience}) recipients",
                [$id, "broadcast:{$id}", $session['value'], time(), ...$params],
            );
            $this->saveSession($user, null);

            return $id;
        });
        $this->broadcastInfo($user, $id, false);
    }

    private function broadcastInfo(int $user, int $id, bool $stop): void
    {
        $rule = $this->row("SELECT * FROM {{read:automation_rules}} WHERE id = ? AND event = 'broadcast'", [$id]);
        if (! $rule) {
            return;
        }
        if ($stop) {
            $this->query('UPDATE goodman_automation_rules SET enabled = 0 WHERE {{store}} = store_id AND id = ?', [$id]);
            $this->query("UPDATE goodman_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND rule_id = ? AND state = 'pending'", [$id]);
        }
        $counts = $this->query('SELECT state, COUNT(*) AS count FROM {{read:automation_jobs}} WHERE rule_id = ? GROUP BY state', [$id])
            ->fetchAll(PDO::FETCH_KEY_PAIR) + ['pending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        $buttons = [[$this->button('← К рассылкам', 'broadcast:0')]];
        if ($counts['pending']) {
            array_unshift($buttons, [$this->button('⏹ Отменить оставшиеся', "broadcast_stop:{$id}")]);
        }
        $buttons[] = [$this->button('🤖 В раздел «Чат-бот»', 'cb_menu')];
        $this->send($user, "Рассылка #{$id}\nОтправлено — {$counts['sent']}\nОжидает — {$counts['pending']}\nОшибки — {$counts['failed']}"
            ."\nПропущено — {$counts['skipped']}", $buttons);
    }

    private function enqueue(string $event, string $key, int $user, int $course, int $at): void
    {
        $this->query(
            'INSERT OR IGNORE INTO goodman_automation_jobs (store_id, id, rule_id, event_key, user_id, course_id, kind, value, locale, due_at)
             SELECT {{store}}, {{next:automation_jobs}} - 1 + ROW_NUMBER() OVER (), id, ?, ?, ?, kind, value, locale, ? + delay_minutes * 60 FROM {{read:automation_rules}}
             WHERE event = ? AND enabled = 1 AND course_id IN (0, ?)',
            [$key, $user, $course, $at, $event, $course],
        );
    }

    private function scheduleExpiry(int $now): void
    {
        $this->transaction(function () use ($now): void {
            $rows = $this->query(
                'WITH due AS (
                    SELECT g.user_id, g.course_id, MAX(g.expires_at) AS expired_at FROM {{read:access_grants:g}}
                    WHERE g.expires_at BETWEEN ? AND ? AND NOT EXISTS
                      (SELECT 1 FROM {{read:active_access:a}} WHERE a.user_id = g.user_id AND a.course_id = g.course_id)
                    GROUP BY g.user_id, g.course_id
                 )
                 SELECT * FROM due d WHERE NOT EXISTS (SELECT 1 FROM {{read:expired_access:e}} WHERE e.user_id = d.user_id
                     AND e.course_id = d.course_id AND e.expired_at = d.expired_at) LIMIT 100',
                [$now - GoodmanConfig::DAY, $now],
            )->fetchAll();
            foreach ($rows as $row) {
                $this->query('INSERT OR IGNORE INTO goodman_expired_access (store_id, user_id, course_id, expired_at) VALUES ({{store}}, ?, ?, ?)', [$row['user_id'], $row['course_id'], $row['expired_at']]);
                $this->enqueue('expired', "expired:{$row['course_id']}:{$row['expired_at']}", $row['user_id'], $row['course_id'], $row['expired_at']);
            }
        });
    }

    private function runAutomations(): void
    {
        $now = time();
        $this->scheduleExpiry($now);
        $jobs = $this->query(
            "SELECT j.*, r.enabled FROM {{read:automation_jobs:j}} JOIN {{read:automation_rules:r}} ON r.id = j.rule_id
             WHERE j.state = 'pending' AND j.due_at <= ? ORDER BY j.due_at, j.id LIMIT 100",
            [$now],
        )->fetchAll();

        foreach ($jobs as $job) {
            $user = $job['user_id'];
            $muted = $job['kind'] !== 'tag' && $job['kind'] !== 'invite'
                && $this->row('SELECT 1 FROM {{read:muted_users}} WHERE user_id = ?', [$user]);
            if (! $job['enabled'] || $muted || ($job['locale'] !== '*' && $this->language($user) !== $job['locale'])) {
                $this->query("UPDATE goodman_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND id = ?", [$job['id']]);

                continue;
            }
            if (str_starts_with($job['event_key'], 'purchase:')
                && $this->row('SELECT 1 FROM {{read:payments}} WHERE id = ? AND refunded_at IS NOT NULL', [(int) substr($job['event_key'], 9)])) {
                $this->query("UPDATE goodman_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND id = ?", [$job['id']]);

                continue;
            }
            if (str_starts_with($job['event_key'], 'external_purchase:')) {
                $order = $this->checkout?->order((int) substr($job['event_key'], strlen('external_purchase:')));
                if (($order['state'] ?? '') !== 'paid') {
                    $this->query("UPDATE goodman_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND id = ?", [$job['id']]);

                    continue;
                }
            }
            try {
                $this->runAction($job);
                $this->query("UPDATE goodman_automation_jobs SET state = 'sent' WHERE {{store}} = store_id AND id = ?", [$job['id']]);
                usleep(80_000);
            } catch (TelegramError $exception) {
                error_log($exception->getMessage());
                $attempts = $job['attempts'] + 1;
                if (in_array($exception->getCode(), [400, 403], true) || $attempts >= 8) {
                    $this->query("UPDATE goodman_automation_jobs SET state = 'failed', attempts = ? WHERE {{store}} = store_id AND id = ?", [$attempts, $job['id']]);

                    continue;
                }
                $this->query('UPDATE goodman_automation_jobs SET due_at = ?, attempts = ? WHERE {{store}} = store_id AND id = ?',
                    [time() + min(3600, 60 * 2 ** $attempts), $attempts, $job['id']]);
                if ($exception->getCode() === 429) {
                    break;
                }
            }
        }
    }

    private function runAction(array $job): void
    {
        $user = $job['user_id'];
        $value = $job['value'];
        switch ($job['kind']) {
            case 'message':
                if (str_starts_with($job['event_key'], 'broadcast:')) {
                    $sub = $this->row('SELECT first_name, username FROM {{read:subscribers}} WHERE user_id = ?', [$user]);
                    $value = strtr($value, [
                        '{id}' => (string) $user,
                        '{first_name}' => $sub['first_name'] ?? '',
                        '{username}' => ! empty($sub['username']) ? '@'.$sub['username'] : '',
                    ]);
                }
                $this->send($user, $value, protected: true);

                return;
            case 'link':
                [$url, $text] = array_pad(explode("\n", $value, 2), 2, '');
                $label = $this->ui($user, 'open_link');
                $this->send($user, trim($text) ?: $label, [[['text' => $label, 'url' => trim($url)]]], protected: true);

                return;
            case 'course':
                $this->course($user, (int) $value);

                return;
            case 'tag':
                $this->query('INSERT OR IGNORE INTO goodman_subscriber_tags (store_id, user_id, tag) VALUES ({{store}}, ?, ?)', [$user, $value]);

                return;
            case 'invite':
                if ($this->access($user, $job['course_id'])) {
                    $this->invite($user, $job['course_id'], (int) $value);
                }

                return;
            case 'form':
                $this->startForm($user, (int) $value);

                return;
        }
    }
}
