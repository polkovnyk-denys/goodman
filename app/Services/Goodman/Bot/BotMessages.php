<?php

declare(strict_types=1);

namespace App\Services\Goodman\Bot;

use App\Services\Goodman\GoodmanConfig;
use App\Services\Goodman\GoodmanLocale;

trait BotMessages
{
    private const BOT_MESSAGE_SLOTS = [
        'home_intro' => 'Приветствие',
        'course_catalog' => 'Выбор продукта',
        'stars_offer' => 'Комментарий к платежу',
        'order_email' => 'Почта',
        'payment_received' => 'После совершения платежа',
        'support_intro' => 'Поддержка',
        'referral_intro' => 'Реферальная программа',
        'subscription_required' => 'Обязательная подписка',
        'sales_unavailable' => 'Закрытие продаж',
        'user_agreement' => 'Пользовательское соглашение',
        'privacy_policy' => 'Политика конфиденциальности',
        'public_offer' => 'Публичная оферта',
        'subscription_offer' => 'Публичная оферта о подписке',
    ];

    private const LEGAL_SLOTS = [
        'user_agreement',
        'privacy_policy',
        'public_offer',
        'subscription_offer',
    ];

    private const MEDIA_LABELS = [
        'photo' => 'Фото',
        'video' => 'Видео',
        'animation' => 'Анимация',
        'document' => 'Документ',
        'audio' => 'Аудио',
        'voice' => 'Голосовое',
        'video_note' => 'Видеосообщение',
    ];

    private function sellingLocale(): string
    {
        return GoodmanLocale::resolve($this->setting('default_language', GoodmanLocale::DEFAULT));
    }

    private function botMessageSlot(string $locale, string $slot): ?array
    {
        $row = $this->row('SELECT * FROM {{read:bot_messages}} WHERE locale = ? AND slot = ?', [$locale, $slot]);
        if ($row) {
            return $row;
        }
        $legacy = $this->setting("custom_msg_{$locale}_{$slot}");
        if ($legacy !== '') {
            return [
                'locale' => $locale,
                'slot' => $slot,
                'body' => $legacy,
                'media_kind' => null,
                'file_id' => null,
                'url' => null,
            ];
        }

        return null;
    }

    private function replacePlaceholders(string $text, array $replace): string
    {
        if ($replace === []) {
            return $text;
        }
        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs[':'.$name] = (string) $value;
        }

        return strtr($text, $pairs);
    }

    private function defaultSlotText(string $locale, string $slot): string
    {
        return match ($slot) {
            'referral_intro' => 'Стандартное сообщение реферальной программы.',
            'user_agreement', 'privacy_policy', 'public_offer', 'subscription_offer' => GoodmanLocale::text($locale, 'terms_intro'),
            default => GoodmanLocale::text($locale, $slot),
        };
    }

    private function sendSlot(
        int $user,
        string $slot,
        string $defaultText,
        array $buttons = [],
        bool $protected = false,
        array $replace = [],
    ): void {
        $locale = $this->control === null ? $this->language($user) : $this->sellingLocale();
        $custom = $this->botMessageSlot($locale, $slot);
        $text = ($custom['body'] ?? '') !== '' ? $this->replacePlaceholders($custom['body'], $replace) : $defaultText;
        if (($custom['url'] ?? '') !== '') {
            array_unshift($buttons, [['text' => $this->ui($user, 'open_link'), 'url' => $custom['url']]]);
        }
        if (($custom['media_kind'] ?? '') !== '' && ($custom['file_id'] ?? '') !== '') {
            $this->sendMaterial($user, $custom['media_kind'], $custom['file_id'], $text, $buttons, $protected);

            return;
        }
        $this->send($user, $text, $buttons, $protected);
    }

    private function configuredLegalSlots(string $locale): array
    {
        $configured = [];
        foreach (self::LEGAL_SLOTS as $slot) {
            $row = $this->botMessageSlot($locale, $slot);
            if ($row && (($row['body'] ?? '') !== '' || ($row['media_kind'] ?? '') !== '' || ($row['url'] ?? '') !== '')) {
                $configured[$slot] = $row;
            }
        }

        return $configured;
    }

    private function legalDocumentButtons(int $user): array
    {
        $locale = $this->control === null ? $this->language($user) : $this->sellingLocale();
        $termsUrl = $this->setting('terms', $this->terms);
        $legal = $this->configuredLegalSlots($locale);
        $buttons = [];
        if ($termsUrl !== '' && ! isset($legal['public_offer'])) {
            $buttons[] = [['text' => $this->ui($user, 'read_terms'), 'url' => $termsUrl]];
        }
        foreach ($legal as $slot => $row) {
            $label = self::BOT_MESSAGE_SLOTS[$slot];
            if (($row['url'] ?? '') !== '') {
                $buttons[] = [['text' => $label, 'url' => $row['url']]];
            } else {
                $buttons[] = [$this->button($label, "doc:{$slot}")];
            }
        }

        return $buttons;
    }

    private function hasOfferConfigured(): bool
    {
        if ($this->setting('terms', $this->terms) !== '') {
            return true;
        }
        $selling = $this->sellingLocale();
        $offer = $this->botMessageSlot($selling, 'public_offer') ?? $this->botMessageSlot(GoodmanLocale::DEFAULT, 'public_offer');

        return $offer !== null && (($offer['body'] ?? '') !== '' || ($offer['media_kind'] ?? '') !== '' || ($offer['url'] ?? '') !== '');
    }

    private function sendLegalSlot(int $user, string $slot): void
    {
        if (! in_array($slot, self::LEGAL_SLOTS, true)) {
            return;
        }
        $locale = $this->control === null ? $this->language($user) : $this->sellingLocale();
        $row = $this->botMessageSlot($locale, $slot) ?? $this->botMessageSlot($this->sellingLocale(), $slot);
        if (! $row) {
            $this->send($user, $this->ui($user, 'terms_unpublished'));

            return;
        }
        $buttons = [];
        if (($row['url'] ?? '') !== '') {
            $buttons[] = [['text' => self::BOT_MESSAGE_SLOTS[$slot], 'url' => $row['url']]];
        }
        $text = ($row['body'] ?? '') !== '' ? $row['body'] : self::BOT_MESSAGE_SLOTS[$slot];
        if (($row['media_kind'] ?? '') !== '' && ($row['file_id'] ?? '') !== '') {
            $this->sendMaterial($user, $row['media_kind'], $row['file_id'], $text, $buttons, protected: false);

            return;
        }
        $this->send($user, $text, $buttons);
    }

    private function botMessagesMenu(int $user, string $section): void
    {
        $this->saveSession($user, null);
        if ($section === 'welcome') {
            $buttons = [];
            foreach (GoodmanLocale::NAMES as $locale => $name) {
                $prefix = $this->setting('welcome_'.$locale) !== '' ? '● ' : '';
                $buttons[] = $this->button($prefix.$name, "welcome_setting:welcome_{$locale}");
            }
            $rows = array_chunk($buttons, 2);
            $rows[] = [$this->button('← Назад', 'cb_msgs:menu')];
            $this->send($user, "✉️ Приветствия при /start\nВыберите язык, чтобы задать или удалить приветственное сообщение.", $rows);

            return;
        }

        if ($section === 'langs') {
            $selling = $this->sellingLocale();
            $buttons = array_map(
                fn (string $code, string $name): array => $this->button(($code === $selling ? '● ' : '').$name, "cb_msgs:lang.{$code}"),
                array_keys(GoodmanLocale::NAMES),
                array_values(GoodmanLocale::NAMES),
            );
            $this->send($user, 'Выберите язык для редактирования сообщений клиентам.', [
                ...array_chunk($buttons, 2),
                [$this->button('← Назад', 'cb_msgs:menu')],
            ]);

            return;
        }

        $locale = $this->sellingLocale();
        if (preg_match('/^(?:lang|ui_lang)\.([a-z]{2})$/D', $section, $match) && GoodmanLocale::supports($match[1])) {
            $locale = $match[1];
        }

        $buttons = [];
        foreach (self::BOT_MESSAGE_SLOTS as $slot => $label) {
            $row = $this->botMessageSlot($locale, $slot);
            $customized = $row && (($row['body'] ?? '') !== '' || ($row['media_kind'] ?? '') !== '' || ($row['url'] ?? '') !== '');
            $buttons[] = [$this->button(($customized ? '● ' : '').$label, "cb_msg_slot:{$slot}.{$locale}")];
        }
        $buttons[] = [$this->button('🌐 Язык сообщений: '.GoodmanLocale::NAMES[$locale], 'cb_msgs:langs')];
        $buttons[] = [$this->button('👋 Приветствия по языкам (/start)', 'cb_msgs:welcome')];
        $buttons[] = [$this->button('← Назад', 'cb_menu')];

        $text = "✉️ Сообщения от бота\n\n"
            ."Здесь можно управлять сообщениями от бота.\n\n"
            ."ℹ️ Сообщения от бота позволяют индивидуализировать вкладки и разделы в боте для полноценной работы с клиентами.\n"
            .'Язык редактирования: '.GoodmanLocale::NAMES[$locale]." ({$locale}).";
        $this->send($user, $text, $buttons);
    }

    private function botMessageSlotCard(int $user, string $argument): void
    {
        $this->saveSession($user, null);
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot]) || ! GoodmanLocale::supports($locale)) {
            return;
        }
        $row = $this->botMessageSlot($locale, $slot);
        $media = ($row['media_kind'] ?? '') !== '' ? (self::MEDIA_LABELS[$row['media_kind']] ?? $row['media_kind']) : 'Нет';
        $hasText = ($row['body'] ?? '') !== '';
        $hasUrl = ($row['url'] ?? '') !== '';
        $msgStatus = $hasText ? 'Задано' : 'Стандартное';
        $text = '✉️ Сообщения от бота: '.self::BOT_MESSAGE_SLOTS[$slot]."\n"
            .'Язык: '.GoodmanLocale::NAMES[$locale]." ({$locale})\n\n"
            ."Информация:\n"
            ."— Медиа: {$media}\n"
            ."— Сообщение: {$msgStatus}";
        if ($hasUrl) {
            $text .= "\n— Ссылка: {$row['url']}";
        }

        $buttons = [
            [$this->button('📩 Сообщение', "cb_msg_edit:{$slot}.{$locale}"), $this->button('♻️ Сбросить', "cb_msg_reset:{$slot}.{$locale}")],
        ];
        if (($row['media_kind'] ?? '') !== '') {
            $buttons[] = [$this->button('💿 Удалить медиа', "cb_msg_del_media:{$slot}.{$locale}"), $this->button('🖥️ Предпросмотр', "cb_msg_preview:{$slot}.{$locale}")];
        } else {
            $buttons[] = [$this->button('🖥️ Предпросмотр', "cb_msg_preview:{$slot}.{$locale}")];
        }
        $buttons[] = [$this->button('← Назад', "cb_msgs:lang.{$locale}")];
        $this->send($user, $text, $buttons);
    }

    private function beginCustomMessage(int $user, string $argument): void
    {
        if (! preg_match('/^([a-z_]+)\.([a-z]{2})$/D', $argument, $match)
            || ! isset(self::BOT_MESSAGE_SLOTS[$match[1]]) || ! GoodmanLocale::supports($match[2])) {
            return;
        }
        $slot = $match[1];
        $locale = $match[2];
        $this->saveSession($user, ['type' => 'custom_msg', 'slot' => $slot, 'locale' => $locale]);
        $hint = in_array($slot, self::LEGAL_SLOTS, true)
            ? 'Отправьте текст, документ (PDF/файл) или HTTPS-ссылку на документ/сайт.'
            : 'Отправьте текст, фото, видео, анимацию, документ, голосовое или HTTPS-ссылку. Если отправить медиа без подписи, текст останется стандартным.';
        $this->send($user, self::BOT_MESSAGE_SLOTS[$slot].' · '.GoodmanLocale::NAMES[$locale]."\n\n{$hint}", [
            [$this->button('❌ Отмена', "cb_msg_slot:{$slot}.{$locale}")],
        ]);
    }

    private function saveCustomMessage(int $user, array $session, array $message, ?array $content = null): void
    {
        $slot = $session['slot'];
        $locale = $session['locale'];
        $text = trim($message['text'] ?? '');
        $existing = $this->botMessageSlot($locale, $slot) ?? ['body' => null, 'media_kind' => null, 'file_id' => null, 'url' => null];

        if ($text !== '' && ! isset($message['photo']) && ! isset($message['video']) && ! isset($message['document'])
            && ! isset($message['animation']) && ! isset($message['audio']) && ! isset($message['voice']) && ! isset($message['video_note'])) {
            if ($text === '-') {
                $this->upsertBotMessage($locale, $slot, null, $existing['media_kind'], $existing['file_id'], null);
                $this->botMessageSlotCard($user, "{$slot}.{$locale}");

                return;
            }
            if (mb_strlen($text) > 4000) {
                $this->send($user, 'Отправьте текст до 4000 символов.');

                return;
            }
            $lines = preg_split('/\R/u', $text, 2);
            $firstLine = trim($lines[0] ?? '');
            if (GoodmanConfig::https($firstLine)) {
                $body = trim($lines[1] ?? '');
                $this->upsertBotMessage($locale, $slot, $body !== '' ? $body : null, $existing['media_kind'], $existing['file_id'], $firstLine);
            } else {
                $this->upsertBotMessage($locale, $slot, $text, $existing['media_kind'], $existing['file_id'], null);
            }
            $this->botMessageSlotCard($user, "{$slot}.{$locale}");

            return;
        }

        $content ??= $this->lessonContent($message);
        if ($content === null) {
            $this->send($user, 'Отправьте текст, HTTPS-ссылку или поддерживаемый медиафайл/документ.');

            return;
        }
        [$kind, $fileId, $caption] = $content;
        $caption = trim((string) $caption);
        $body = $caption !== '' ? mb_substr($caption, 0, 1024) : $existing['body'];
        $this->upsertBotMessage($locale, $slot, $body, $kind, $fileId, $existing['url']);
        $this->botMessageSlotCard($user, "{$slot}.{$locale}");
    }

    private function upsertBotMessage(string $locale, string $slot, ?string $body, ?string $mediaKind, ?string $fileId, ?string $url): void
    {
        $this->query('DELETE FROM goodman_bot_settings WHERE {{store}} = store_id AND name = ?', ["custom_msg_{$locale}_{$slot}"]);
        if ($body === null && $mediaKind === null && $fileId === null && $url === null) {
            $this->query('DELETE FROM goodman_bot_messages WHERE {{store}} = store_id AND locale = ? AND slot = ?', [$locale, $slot]);

            return;
        }
        $this->query(
            'INSERT INTO goodman_bot_messages (store_id, locale, slot, body, media_kind, file_id, url)
             VALUES ({{store}}, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(store_id, locale, slot) DO UPDATE SET body = excluded.body, media_kind = excluded.media_kind, file_id = excluded.file_id, url = excluded.url',
            [$locale, $slot, $body, $mediaKind, $fileId, $url],
        );
    }

    private function resetBotMessage(int $user, string $argument): void
    {
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot]) || ! GoodmanLocale::supports($locale)) {
            return;
        }
        $this->upsertBotMessage($locale, $slot, null, null, null, null);
        $this->botMessageSlotCard($user, "{$slot}.{$locale}");
    }

    private function deleteBotMessageMedia(int $user, string $argument): void
    {
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot]) || ! GoodmanLocale::supports($locale)) {
            return;
        }
        $existing = $this->botMessageSlot($locale, $slot);
        if ($existing) {
            $this->upsertBotMessage($locale, $slot, $existing['body'], null, null, $existing['url']);
        }
        $this->botMessageSlotCard($user, "{$slot}.{$locale}");
    }

    private function previewBotMessage(int $user, string $argument): void
    {
        [$slot, $locale] = array_pad(explode('.', $argument, 2), 2, $this->sellingLocale());
        if (! isset(self::BOT_MESSAGE_SLOTS[$slot]) || ! GoodmanLocale::supports($locale)) {
            return;
        }
        $row = $this->botMessageSlot($locale, $slot);
        $text = ($row['body'] ?? '') !== '' ? $row['body'] : $this->defaultSlotText($locale, $slot);
        $buttons = [];
        if (($row['url'] ?? '') !== '') {
            $buttons[] = [['text' => GoodmanLocale::text($locale, 'open_link'), 'url' => $row['url']]];
        }
        if (($row['media_kind'] ?? '') !== '' && ($row['file_id'] ?? '') !== '') {
            $this->sendMaterial($user, $row['media_kind'], $row['file_id'], $text, $buttons, protected: false);

            return;
        }
        $this->send($user, $text, $buttons);
    }
}
