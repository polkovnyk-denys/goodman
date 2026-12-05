<?php

declare(strict_types=1);

namespace App\Services\Goodman\Bot;

use App\Services\Goodman\GoodmanConfig;
use App\Services\Goodman\Payments\GoodmanCheckout;

trait PromoAdministration
{
    private function hasActivePromos(?int $courseId = null): bool
    {
        $now = time();
        if ($courseId === null) {
            return $this->row(
                'SELECT 1 FROM {{read:promo_codes}} WHERE enabled = 1 AND (max_uses = 0 OR uses < max_uses) AND (expires_at IS NULL OR expires_at > ?) LIMIT 1',
                [$now],
            ) !== null;
        }

        return $this->row(
            'SELECT 1 FROM {{read:promo_codes}} WHERE enabled = 1 AND course_id IN (0, ?) AND (max_uses = 0 OR uses < max_uses) AND (expires_at IS NULL OR expires_at > ?) LIMIT 1',
            [$courseId, $now],
        ) !== null;
    }

    private function findValidPromo(string $code, int $courseId): ?array
    {
        $normalized = mb_strtoupper(trim($code));
        if ($normalized === '' || ! preg_match('/^[A-Z0-9_-]{2,32}$/D', $normalized)) {
            return null;
        }

        return $this->row(
            'SELECT * FROM {{read:promo_codes}}
             WHERE code = ? AND enabled = 1 AND course_id IN (0, ?)
               AND (max_uses = 0 OR uses < max_uses) AND (expires_at IS NULL OR expires_at > ?)',
            [$normalized, $courseId, time()],
        );
    }

    private function promoList(int $user, int $page): void
    {
        $this->saveSession($user, null);
        $limit = GoodmanConfig::PAGE + 1;
        $promos = $this->query(
            'SELECT * FROM {{read:promo_codes}} ORDER BY id DESC LIMIT ? OFFSET ?',
            [$limit, $page * GoodmanConfig::PAGE],
        )->fetchAll();
        $buttons = [[$this->button('➕ Создать промокод', 'cb_promo_new')]];
        foreach (array_slice($promos, 0, GoodmanConfig::PAGE) as $promo) {
            $status = $promo['enabled'] ? '●' : '○';
            $limitText = $promo['max_uses'] ? "{$promo['uses']}/{$promo['max_uses']}" : (string) $promo['uses'];
            $buttons[] = [$this->button("{$status} {$promo['code']} · -{$promo['percent']}% · {$limitText}", "cb_promo_info:{$promo['id']}")];
        }
        $this->send($user, '🎁 Промокоды для скидок на курсы', $this->pages(
            $user, $buttons, 'cb_promo:', $page, count($promos) === $limit, [$this->button('← Назад', 'cb_menu')],
        ));
    }

    private function beginPromoCreate(int $user): void
    {
        $this->saveSession($user, ['type' => 'promo', 'step' => 'code']);
        $this->send($user, 'Введите код промокода (латинские буквы, цифры, _ или -, от 2 до 32 символов, например SALE20).', [
            [$this->button('❌ Отмена', 'cb_promo:0')],
        ]);
    }

    private function promoSession(int $user, string $step): ?array
    {
        $row = $this->row('SELECT data FROM {{read:admin_sessions}} WHERE user_id = ?', [$user]);
        $session = $row ? json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR) : null;

        return ($session['type'] ?? '') === 'promo' && ($session['step'] ?? '') === $step ? $session : null;
    }

    private function promoInput(int $user, array $session, string $text): void
    {
        if ($session['step'] === 'code') {
            $code = mb_strtoupper(trim($text));
            if (! preg_match('/^[A-Z0-9_-]{2,32}$/D', $code)) {
                $this->send($user, 'Используйте латинские буквы, цифры, _ или -, от 2 до 32 символов.');

                return;
            }
            if ($this->row('SELECT 1 FROM {{read:promo_codes}} WHERE code = ?', [$code])) {
                $this->send($user, 'Такой промокод уже существует. Введите другой.');

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'percent', 'code' => $code]);
            $this->send($user, 'Введите размер скидки в процентах (целое число от 1 до 100).', [
                [$this->button('❌ Отмена', 'cb_promo:0')],
            ]);

            return;
        }
        if ($session['step'] === 'percent') {
            $percent = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
            if ($percent === false) {
                $this->send($user, 'Введите целое число от 1 до 100.');

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'course', 'percent' => $percent]);
            $this->send($user, 'Отправьте числовой ID курса, на который действует промокод, или выберите «На все курсы».', [
                [$this->button('🌐 На все курсы', 'cb_promo_target:0')],
                [$this->button('❌ Отмена', 'cb_promo:0')],
            ]);

            return;
        }
        if ($session['step'] === 'course') {
            if (! ctype_digit($text) || ((int) $text > 0 && ! $this->getCourse((int) $text))) {
                $this->send($user, 'Укажите существующий ID курса или 0.');

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'max_uses', 'course_id' => (int) $text]);
            $this->send($user, 'Введите максимальное число использований (целое число от 1 до 100000) или 0 для безлимита.', [
                [$this->button('❌ Отмена', 'cb_promo:0')],
            ]);

            return;
        }
        if ($session['step'] === 'max_uses') {
            $maxUses = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
            if ($maxUses === false) {
                $this->send($user, 'Введите целое число от 0 до 100000.');

                return;
            }
            $this->saveSession($user, [...$session, 'step' => 'days', 'max_uses' => $maxUses]);
            $this->send($user, 'Через сколько дней истекает промокод? Введите 0 для бессрочного промокода.', [
                [$this->button('❌ Отмена', 'cb_promo:0')],
            ]);

            return;
        }
        if ($session['step'] === 'days') {
            $days = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]);
            if ($days === false) {
                $this->send($user, 'Введите целое число от 0 до 3650.');

                return;
            }
            $expiresAt = $days > 0 ? time() + $days * GoodmanConfig::DAY : null;
            $id = $this->transaction(function () use ($session, $expiresAt): int {
                $this->query(
                    'INSERT INTO goodman_promo_codes (store_id, id, code, percent, course_id, max_uses, uses, expires_at, enabled, created_at)
                     VALUES ({{store}}, {{next:promo_codes}}, ?, ?, ?, ?, 0, ?, 1, ?)',
                    [$session['code'], $session['percent'], $session['course_id'], $session['max_uses'], $expiresAt, time()],
                );

                return (int) $this->database->lastInsertId();
            });
            $this->saveSession($user, null);
            $this->promoInfo($user, $id);
        }
    }

    private function selectPromoTarget(int $user, int $course): void
    {
        $session = $this->promoSession($user, 'course');
        if (! $session || ($course > 0 && ! $this->getCourse($course))) {
            return;
        }
        $this->saveSession($user, [...$session, 'step' => 'max_uses', 'course_id' => $course]);
        $this->send($user, 'Введите максимальное число использований (целое число от 1 до 100000) или 0 для безлимита.', [
            [$this->button('❌ Отмена', 'cb_promo:0')],
        ]);
    }

    private function promoInfo(int $user, int $id): void
    {
        $promo = $this->row('SELECT * FROM {{read:promo_codes}} WHERE id = ?', [$id]);
        if (! $promo) {
            $this->promoList($user, 0);

            return;
        }
        $status = $promo['enabled'] ? 'включён' : 'выключен';
        $target = $promo['course_id'] ? "курс #{$promo['course_id']}" : 'все курсы';
        $limit = $promo['max_uses'] ? "{$promo['uses']} из {$promo['max_uses']}" : "{$promo['uses']} (без лимита)";
        $expires = $promo['expires_at'] ? $this->date((int) $promo['expires_at']) : 'бессрочный';
        $text = "🎁 Промокод {$promo['code']}\n"
            ."Скидка: {$promo['percent']}%\n"
            ."Статус: {$status}\n"
            ."Область: {$target}\n"
            ."Использований: {$limit}\n"
            ."Действует до: {$expires}";
        $this->send($user, $text, [
            [$this->button($promo['enabled'] ? '🔴 Выключить' : '🟢 Включить', "cb_promo_toggle:{$id}")],
            [$this->button('🗑 Удалить', "cb_promo_del:{$id}")],
            [$this->button('← К промокодам', 'cb_promo:0')],
        ]);
    }

    private function togglePromo(int $user, int $id): void
    {
        $this->query('UPDATE goodman_promo_codes SET enabled = 1 - enabled WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->promoInfo($user, $id);
    }

    private function deletePromo(int $user, int $id): void
    {
        $this->query('DELETE FROM goodman_promo_codes WHERE {{store}} = store_id AND id = ?', [$id]);
        $this->promoList($user, 0);
    }

    private function beginEnterPromo(int $user, int $courseId): void
    {
        $course = $this->getCourse($courseId);
        if (! $course || ! $course['published'] || ! $this->hasActivePromos($courseId)) {
            $this->course($user, $courseId);

            return;
        }
        $this->saveSubscriberState($user, ['type' => 'buyer_promo', 'course' => $courseId]);
        $this->send($user, $this->ui($user, 'promo_prompt'), [
            [$this->button($this->ui($user, 'back_course'), "course:{$courseId}")],
        ]);
    }

    private function submitBuyerPromo(int $user, string $text): bool
    {
        if ($this->control !== null || $text === '' || str_starts_with($text, '/')) {
            return false;
        }
        $state = $this->subscriberState($user);
        if (($state['type'] ?? '') !== 'buyer_promo') {
            return false;
        }
        $courseId = (int) $state['course'];
        $promo = $this->findValidPromo($text, $courseId);
        if (! $promo) {
            $this->send($user, $this->ui($user, 'promo_invalid'), [
                [$this->button($this->ui($user, 'back_course'), "course:{$courseId}")],
            ]);

            return true;
        }
        $this->clearSubscriberState($user);
        $this->purchaseTerms($user, $courseId, $promo);

        return true;
    }

    private static function discountedAmount(int $amount, int $percent): int
    {
        return GoodmanCheckout::discountedAmount($amount, $percent);
    }
}
