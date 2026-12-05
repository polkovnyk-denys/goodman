<?php

declare(strict_types=1);

namespace App\Services\Goodman\Bot;

use App\Services\Goodman\GoodmanConfig;
use App\Services\Goodman\Payments\CheckoutError;
use App\Services\Goodman\Payments\GoodmanCheckout;
use App\Services\Goodman\Payments\GoodmanGateways;
use App\Services\Goodman\Telegram\TelegramError;
use PDO;

trait CheckoutAdministration
{
    private function isTestPaymentEnabled(): bool
    {
        if ($this->checkout !== null) {
            return (bool) ($this->checkout->providers()['test'] ?? false);
        }

        return $this->setting('test_payment_enabled', '0') === '1';
    }

    private function paymentServiceProviders(): array
    {
        return array_values(array_diff(
            array_keys(GoodmanCheckout::PROVIDERS),
            ['manual', 'test', ...GoodmanGateways::CRYPTO],
        ));
    }

    private function checkoutSettings(int $user): void
    {
        $this->saveSession($user, null);
        $providers = $this->checkout?->providers() ?? [];

        $cryptoActive = count(array_filter(
            GoodmanGateways::CRYPTO,
            static fn (string $name): bool => (bool) ($providers[$name] ?? false),
        ));
        $cryptoLabel = '🪙 Криптовалюта'.($cryptoActive ? " · подключено ({$cryptoActive})" : '');

        $manualState = ! isset($providers['manual']) ? '' : ($providers['manual'] ? ' · подключено' : ' · выключено');

        $starsState = ! $this->starsEnabledSetting()
            ? ' · выключено'
            : ($this->starsConfigured() ? ' · подключено' : ' · не настроено');

        $servicesActive = count(array_filter(
            $this->paymentServiceProviders(),
            static fn (string $name): bool => (bool) ($providers[$name] ?? false),
        ));
        $servicesLabel = '🏦 Платёжные сервисы'.($servicesActive ? " · подключено ({$servicesActive})" : '');

        $testState = $this->isTestPaymentEnabled()
            ? ' · включено'
            : ($this->setting('test_payment_enabled', '') !== '' || isset($providers['test']) ? ' · выключено' : '');

        $text = "Платёжные системы\nЗдесь можно управлять способами оплаты для курсов.";
        if (! $this->checkout) {
            $text .= "\n\nДля работы веб-кассы (криптовалюта, карта и платёжные сервисы) администратор сервера задаёт GOODMAN_CHECKOUT_URL и GOODMAN_PROJECT_KEY.";
        }

        $this->send($user, $text, [
            [$this->button($cryptoLabel, 'ext_cat:crypto')],
            [$this->button('💳 Оплата на карту'.$manualState, 'ext_detail:manual')],
            [$this->button('Telegram Stars ⭐'.$starsState, 'ext_stars')],
            [$this->button($servicesLabel, 'ext_cat:services')],
            [$this->button('🧪 Без оплаты (для тестов)'.$testState, 'ext_detail:test')],
            [$this->button('⚙️ Кабинет автора', 'admin:0')],
        ]);
    }

    private function checkoutCategory(int $user, string $category): void
    {
        if (! in_array($category, ['crypto', 'services'], true)) {
            return;
        }
        $this->saveSession($user, null);
        $back = [$this->button('← К платёжным системам', 'ext_cfg')];
        if (! $this->checkout) {
            $this->send($user, 'Для веб-кассы администратор сервера задаёт GOODMAN_CHECKOUT_URL и GOODMAN_PROJECT_KEY.', [$back]);

            return;
        }

        $providers = $this->checkout->providers();
        $names = $category === 'crypto' ? GoodmanGateways::CRYPTO : $this->paymentServiceProviders();
        $buttons = [];
        foreach ($names as $name) {
            $label = GoodmanCheckout::PROVIDERS[$name];
            $state = ! isset($providers[$name]) ? '' : ($providers[$name] ? ' · подключено' : ' · выключено');
            $buttons[] = [$this->button($label.$state, "ext_detail:{$name}")];
        }
        $title = $category === 'crypto'
            ? 'Криптовалюта. Выберите способ оплаты.'
            : 'Платёжные сервисы. Выберите способ оплаты.';
        $this->send($user, $title, [...$buttons, $back]);
    }

    private function checkoutStars(int $user): void
    {
        $this->saveSession($user, null);
        $enabled = $this->starsEnabledSetting();
        $configured = $this->starsConfigured();
        $status = ! $enabled
            ? 'выключено'
            : ($configured ? 'подключено' : 'не настроено');
        $text = "Telegram Stars ⭐ · XTR\n"
            ."Оплата цифровых курсов внутри Telegram. Цену в ⭐ задавайте в настройках каждого курса.\n\n"
            ."Статус: {$status}.";
        if (! $configured) {
            $text .= "\nДля приёма Telegram Stars укажите ссылку на условия покупки и настройте поддержку в настройках бота.";
        }
        $toggle = $enabled ? 'off' : 'on';
        $this->send($user, $text, [
            [$this->button($enabled ? '🔴 Выключить' : '🟢 Включить', "ext_stars_toggle:{$toggle}")],
            [$this->button('⚙️ Настройки бота', 'settings')],
            [$this->button('← К платёжным системам', 'ext_cfg')],
        ]);
    }

    private function toggleStars(int $user, string $argument): void
    {
        if (! in_array($argument, ['on', 'off'], true)) {
            return;
        }
        $this->setSetting('stars_enabled', $argument === 'on' ? '1' : '0');
        $this->checkoutStars($user);
    }

    private function testPaymentSettings(int $user, ?string $notice = null): void
    {
        $this->saveSession($user, null);
        $enabled = $this->isTestPaymentEnabled();
        $text = "Без оплаты (для тестов)\n\n"
            .'Тестовый режим для проверки всей воронки без реальной оплаты: оформление заказа, выдача доступа, уроки, автоматизации «Успешная оплата» и закрытые каналы.';
        if ($this->checkout !== null) {
            $text .= "\nНа сайте способ появится на страницах всех опубликованных курсов в разделе «Веб-продажи», а также в карточке курса внутри бота.";
        } else {
            $text .= "\nВнутри бота появится кнопка тестовой покупки на опубликованных курсах. Для тестирования веб-кассы настройте GOODMAN_CHECKOUT_URL и GOODMAN_PROJECT_KEY.";
        }
        $text .= $enabled
            ? "\n\n⚠ Режим включён: любой пользователь с ссылкой на курс или из каталога сможет получить доступ без оплаты. Не забудьте выключить после тестирования."
            : "\n\nСейчас режим выключен.";
        if ($notice !== null) {
            $text .= "\n\n".$notice;
        }
        $toggle = $enabled ? 'off' : 'on';
        $buttons = [[$this->button($enabled ? '🔴 Выключить' : '🟢 Включить', "ext_toggle:test.{$toggle}")]];
        if ($this->hasTestAccess($user)) {
            $buttons[] = [$this->button('♻️ Сбросить мой тестовый доступ', 'ext_test_reset')];
        }
        $buttons[] = [$this->button('← К платёжным системам', 'ext_cfg')];
        $this->send($user, $text, $buttons);
    }

    private function checkoutProvider(int $user, string $provider): void
    {
        if ($provider === 'test') {
            $this->testPaymentSettings($user);

            return;
        }
        if (! $this->checkout || ! isset(GoodmanCheckout::PROVIDERS[$provider])) {
            return;
        }
        $this->saveSession($user, null);
        $providers = $this->checkout->providers();
        $name = $provider === 'manual' ? 'Оплата на карту' : GoodmanCheckout::PROVIDERS[$provider];
        $currency = GoodmanCheckout::currency($provider);
        $text = "{$name} · {$currency}";
        if ($provider !== 'manual') {
            $text .= $provider === 'tochka' ? "\n\nRedirect URI: ".$this->checkout->tochkaRedirect()
                : "\n\nВебхук: ".$this->checkout->link('webhook', ['provider' => $provider]);
        }
        $details = match ($provider) {
            'stripe' => 'Выберите события checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.expired и charge.refunded.',
            'crypto' => 'Включите уведомления об оплате счетов Crypto Pay.',
            'yoomoney' => 'Укажите этот адрес в HTTP-уведомлениях кошелька. Используйте кошелёк, которому доступны такие переводы.',
            'yookassa' => 'Включите уведомление payment.succeeded.',
            'robokassa_ru', 'robokassa_kz' => 'Укажите адрес как Result URL с методом POST. Выберите алгоритм SHA-256 в технических настройках магазина.',
            'paypal' => 'Включите CHECKOUT.ORDER.APPROVED и PAYMENT.CAPTURE.COMPLETED.',
            'wayforpay' => 'Добавьте домен веб-кассы в настройках магазина WayForPay. Установите цену курса в UAH. Goodman передаёт адрес уведомления при создании заказа.',
            'lemon' => 'Включите order_created для боевого магазина. Для курса укажите ID разового варианта товара в меню «Веб-продажи». Цена в Goodman задаётся в USD.',
            'polar' => 'Включите order.paid в боевой организации. Для курса укажите ID разового товара в меню «Веб-продажи». Цена в Goodman задаётся в USD.',
            'dodo' => 'Включите payment.succeeded в Live Mode. Привяжите к курсу разовый товар в USD с той же ценой. Скидки и локальное ценообразование для этого товара должны быть выключены.',
            'paddle' => 'Включите transaction.completed и укажите одобренный Paddle домен в Default payment link. Настройте Paddle Checkout без поля промокода. Для курса укажите ID одобренного товара. Цена в Goodman задаётся в USD.',
            'revenuecat' => 'Создайте Web Purchase Link с RevenueCat Billing и одним разовым товаром в USD. Поставьте ту же цену, что и в Goodman. Включите NON_RENEWING_PURCHASE и укажите Authorization со значением Bearer и вашим токеном.',
            'superwall' => 'Подключите Stripe к Superwall. Создайте веб-пейволл с одной разовой ценой в USD. Укажите этот адрес в Stripe Webhooks для checkout.session.completed и checkout.session.async_payment_succeeded.',
            'cloudpayments' => 'Настройте уведомления Pay при одностадийной оплате и формат POST.',
            'paykeeper' => 'Включите проверку подписи параметров формы и укажите этот адрес для POST-оповещений об оплате.',
            'prodamus' => 'В боевой форме добавьте этот адрес для POST-уведомлений об оплате. Проверьте, что деморежим выключен.',
            'tochka' => 'Введите customerCode и merchantId, затем подтвердите подключение в интернет-банке. Goodman проверяет оплату через API банка.',
            'cryptocom' => 'Подпишитесь на событие payment.captured.',
            'manual' => 'Покупатель вводит номер перевода на сайте. Проверяйте поступление в банке и подтверждайте заказ в кабинете курса.',
            default => 'Подключите уведомления об успешной оплате. Адрес передаётся при выставлении счёта, если провайдер его принимает.',
        };
        $buttons = [[$this->button($provider === 'manual' ? '📋 Реквизиты' : '🔑 Ключи подключения', "ext_connect:{$provider}")]];
        if (isset($providers[$provider])) {
            $toggle = $providers[$provider] ? 'off' : 'on';
            $buttons[] = [$this->button($providers[$provider] ? '🔴 Выключить' : '🟢 Включить', "ext_toggle:{$provider}.{$toggle}")];
        }
        $backAction = match (true) {
            $provider === 'manual' => 'ext_cfg',
            in_array($provider, GoodmanGateways::CRYPTO, true) => 'ext_cat:crypto',
            default => 'ext_cat:services',
        };
        $backLabel = $backAction === 'ext_cfg' ? '← К платёжным системам' : '← Назад к списку';
        $buttons[] = [$this->button($backLabel, $backAction)];
        $this->send($user, $text."\n\n".$details, $buttons);
    }

    private function beginCheckoutCredentials(int $user, string $provider): void
    {
        if (! $this->checkout || $provider === 'test' || ! isset(GoodmanCheckout::PROVIDERS[$provider])) {
            return;
        }
        $this->saveSession($user, ['type' => 'checkout_credentials', 'provider' => $provider]);
        $prompt = match ($provider) {
            'stripe' => 'Отправьте одним сообщением боевой ключ Stripe (sk_live_ или rk_live_) на первой строке и секрет вебхука whsec_ на второй.',
            'crypto' => 'Отправьте API-токен приложения Crypto Pay из @CryptoBot.',
            default => "Отправьте одним сообщением по одному значению на строку.\n".implode("\n", GoodmanGateways::CREDENTIALS[$provider]),
        };
        if ($provider !== 'manual' && $provider !== 'tochka') {
            $prompt .= "\nЯ удалю сообщение с ключами после получения.";
        }
        $this->send($user, $prompt, [[$this->button('❌ Отмена', "ext_detail:{$provider}")]]);
    }

    private function saveCheckoutCredentials(int $user, array $session, string $text, ?int $messageId): void
    {
        if (! $this->checkout || $session['provider'] === 'test') {
            return;
        }
        $provider = $session['provider'];
        $parts = array_map('trim', preg_split('/\R/u', $text));
        [$key, $secret, $extra, $extra2] = array_pad($parts, 4, '');
        $valid = match ($provider) {
            'stripe' => count($parts) === 2 && preg_match('/^(?:sk|rk)_live_[A-Za-z0-9]{12,}$/D', $key)
                && preg_match('/^whsec_[A-Za-z0-9]{12,}$/D', $secret),
            'crypto' => count($parts) === 1 && preg_match('/^[0-9]+:[A-Za-z0-9_-]{20,}$/D', $key),
            default => (count($parts) === count(GoodmanGateways::CREDENTIALS[$provider]) || ($provider === 'p24' && count($parts) === 3))
                && ! in_array('', $parts, true) && ! preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)
                && match ($provider) {
                    'paykeeper' => preg_match('~^https://[a-z0-9.-]+\.server\.paykeeper\.ru/create/?$~iD', $key) === 1,
                    'prodamus' => preg_match('~^https://[a-z0-9-]+\.payform\.ru/?$~iD', $key) === 1,
                    'yoomoney' => ctype_digit($key),
                    'cryptocom' => str_starts_with($key, 'sk_live_'),
                    'tochka' => preg_match('/^[0-9]{9}$/D', $key) && preg_match('/^[0-9]{15}$/D', $secret),
                    'p24' => preg_match('/^[0-9]{1,10}$/D', $key) && ($extra2 === '' || preg_match('/^[0-9]{1,10}$/D', $extra2)),
                    'lemon' => preg_match('/^[1-9][0-9]{0,14}$/D', $extra),
                    'paddle' => str_starts_with($key, 'pdl_live_'),
                    'revenuecat' => str_starts_with($key, 'sk_') && preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret)
                        && preg_match('/^proj[A-Za-z0-9_]{4,64}$/D', $extra),
                    'superwall' => preg_match('/^(?:sk|rk)_live_[A-Za-z0-9]{12,}$/D', $key) && str_starts_with($secret, 'whsec_'),
                    default => true,
                },
        };
        if ($messageId !== null && ! in_array($provider, ['manual', 'tochka'], true) && $text !== '') {
            try {
                ($this->control ?? $this->api)('deleteMessage', ['chat_id' => $user, 'message_id' => $messageId]);
            } catch (TelegramError $exception) {
                $this->send($user, 'Telegram не удалил сообщение с ключами. Удалите его из чата, обновите ключи у провайдера и попробуйте снова.');

                return;
            }
        }
        if (! $valid) {
            $this->send($user, 'Проверьте число строк и формат данных, затем попробуйте снова.');

            return;
        }
        if ($provider === 'tochka') {
            try {
                $url = $this->checkout->tochkaAuthorization($key, $secret);
            } catch (CheckoutError $exception) {
                $this->send($user, $exception->getMessage());

                return;
            }
            $this->saveSession($user, null);
            $this->send($user, 'Подтвердите доступ к интернет-эквайрингу Точки в браузере.', [
                [['text' => '🏦 Войти в Точку', 'url' => $url]],
                [$this->button('← К настройкам Точки', 'ext_detail:tochka')],
            ]);

            return;
        }
        $this->checkout->saveProvider($provider, $key, $secret, ['extra1' => $extra, 'extra2' => $extra2]);
        $this->checkoutProvider($user, $provider);
    }

    private function toggleCheckoutProvider(int $user, string $argument): void
    {
        if (! preg_match('/^([a-z_0-9]+)\.(on|off)$/D', $argument, $matches)
            || ! isset(GoodmanCheckout::PROVIDERS[$matches[1]])) {
            return;
        }
        $provider = $matches[1];
        $enabled = $matches[2] === 'on';
        if ($provider === 'test') {
            $this->setSetting('test_payment_enabled', $enabled ? '1' : '0');
            if ($this->checkout !== null) {
                if ($enabled) {
                    $this->checkout->saveProvider('test', 'test', '');
                } else {
                    $this->checkout->setProviderEnabled('test', false);
                }
            }
            $this->testPaymentSettings($user);

            return;
        }
        if (! $this->checkout) {
            return;
        }
        $this->checkout->setProviderEnabled($provider, $enabled);
        $this->checkoutProvider($user, $provider);
    }

    private function testExternalOrderIds(int $user): array
    {
        return array_map('intval', $this->query(
            "SELECT id FROM {{read:external_orders}} WHERE provider = 'test' AND claimed_by = ?",
            [$user],
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    private function hasTestAccess(int $user): bool
    {
        if ($this->row("SELECT 1 FROM {{read:access_grants}} WHERE user_id = ? AND source LIKE 'test:%' LIMIT 1", [$user])) {
            return true;
        }
        foreach ($this->testExternalOrderIds($user) as $orderId) {
            if ($this->row('SELECT 1 FROM {{read:access_grants}} WHERE user_id = ? AND source = ? LIMIT 1', [$user, "external:{$orderId}"])) {
                return true;
            }
        }

        return false;
    }

    private function resetTestAccess(int $user): void
    {
        $this->transaction(function () use ($user): void {
            $orderIds = $this->testExternalOrderIds($user);
            $affectedCourses = $this->query(
                "SELECT DISTINCT course_id FROM {{read:access_grants}} WHERE user_id = ? AND source LIKE 'test:%'",
                [$user],
            )->fetchAll(PDO::FETCH_COLUMN);

            $this->query("DELETE FROM goodman_access_grants WHERE {{store}} = store_id AND user_id = ? AND source LIKE 'test:%'", [$user]);
            foreach ($orderIds as $orderId) {
                $source = "external:{$orderId}";
                foreach ($this->query('SELECT DISTINCT course_id FROM {{read:access_grants}} WHERE user_id = ? AND source = ?', [$user, $source])->fetchAll(PDO::FETCH_COLUMN) as $courseId) {
                    $affectedCourses[] = $courseId;
                }
                $this->query('DELETE FROM goodman_access_grants WHERE {{store}} = store_id AND user_id = ? AND source = ?', [$user, $source]);
                $this->query("UPDATE goodman_external_orders SET state = 'revoked' WHERE {{store}} = store_id AND id = ? AND provider = 'test' AND state = 'paid'", [$orderId]);
            }
            $this->query(
                "UPDATE goodman_automation_jobs SET state = 'skipped' WHERE {{store}} = store_id AND user_id = ? AND state = 'pending' AND event_key LIKE ?",
                [$user, "test_purchase:{$user}:%"],
            );

            foreach (array_unique(array_map('intval', $affectedCourses)) as $courseId) {
                if ($this->row('SELECT 1 FROM {{read:access_grants}} WHERE user_id = ? AND course_id = ? LIMIT 1', [$user, $courseId])) {
                    continue;
                }
                $this->query(
                    'DELETE FROM goodman_progress WHERE {{store}} = store_id AND user_id = ? AND lesson_id IN (SELECT id FROM {{read:lessons}} WHERE course_id = ?)',
                    [$user, $courseId],
                );
                $this->query(
                    'DELETE FROM goodman_notifications WHERE {{store}} = store_id AND user_id = ? AND lesson_id IN (SELECT id FROM {{read:lessons}} WHERE course_id = ?)',
                    [$user, $courseId],
                );
                $this->query('DELETE FROM goodman_managed_access WHERE {{store}} = store_id AND user_id = ? AND course_id = ?', [$user, $courseId]);
                $this->query('DELETE FROM goodman_enrollments WHERE {{store}} = store_id AND user_id = ? AND course_id = ?', [$user, $courseId]);
            }
        });

        $this->testPaymentSettings($user, 'Тестовый доступ сброшен.');
    }

    private function externalCourse(int $user, int $id): void
    {
        $course = $this->getCourse($id);
        if (! $course || ! $this->checkout) {
            return;
        }
        $this->saveSession($user, null);
        $prices = [];
        $buttons = [];
        foreach (array_unique(['USD', ...array_values(GoodmanGateways::CURRENCIES)]) as $currency) {
            $cents = $this->checkout->price($id, $currency);
            if ($cents !== null) {
                $prices[] = GoodmanCheckout::textAmount($cents).' '.$currency;
            }
            $buttons[] = [$this->button("💵 Цена {$currency}", "ext_currency:{$id}.{$currency}")];
        }
        foreach (GoodmanGateways::CATALOG as $provider => $field) {
            $configured = $this->checkout->courseProduct($id, $provider) !== null;
            $label = GoodmanCheckout::PROVIDERS[$provider].($configured ? ' · товар привязан' : ' · привязать товар');
            $buttons[] = [$this->button($label, "ext_product:{$id}.{$provider}")];
        }
        $text = "{$course['title']}\nЦены на сайте — ".($prices ? implode(', ', $prices) : 'не заданы').'.';
        $available = $this->checkout->available($id);
        if ($course['published'] && $available) {
            if (isset($available['test'])) {
                $text .= "\nВключён тестовый режим «Без оплаты».";
            }
            $text .= "\nСтраница продаж: ".$this->checkout->link('course', ['course' => $id]);
        } else {
            $text .= "\nДля веб-продаж опубликуйте курс и задайте цену в валюте включённого провайдера.";
        }
        $this->send($user, $text, [
            ...$buttons,
            [$this->button('💳 Платёжные системы', 'ext_cfg'), $this->button('🧾 Заказы с сайта', "ext_orders:{$id}.0")],
            [$this->button('← К курсу', "admin_course:{$id}")],
        ]);
    }

    private function beginExternalProduct(int $user, string $argument): void
    {
        if (! $this->checkout || ! preg_match('/^([1-9][0-9]{0,17})\.([a-z]+)$/D', $argument, $match)
            || ! isset(GoodmanGateways::CATALOG[$match[2]]) || ! $this->getCourse((int) $match[1])) {
            return;
        }
        $course = (int) $match[1];
        $provider = $match[2];
        $field = GoodmanGateways::CATALOG[$provider];
        $saved = $this->checkout->courseProduct($course, $provider);
        $current = $saved === null ? '' : "\nСейчас привязан {$saved}.";
        $this->saveSession($user, ['type' => 'checkout_product', 'course' => $course, 'provider' => $provider]);
        $this->send($user, "Введите {$field}. Введите 0, чтобы убрать привязку.{$current}", [
            [$this->button('❌ Отмена', "ext_course:{$course}")],
        ]);
    }

    private function saveExternalProduct(int $user, array $session, string $value): void
    {
        $course = $session['course'];
        $provider = $session['provider'];
        if (! $this->checkout || ! $this->getCourse($course)) {
            return;
        }
        if ($value !== '0' && ! GoodmanGateways::validProduct($provider, $value)) {
            $this->send($user, 'Проверьте идентификатор в кабинете продавца и отправьте его ещё раз.');

            return;
        }
        $this->checkout->setCourseProduct($course, $provider, $value === '0' ? null : $value);
        $this->externalCourse($user, $course);
    }

    private function chooseExternalCurrency(int $user, string $argument): void
    {
        if (preg_match('/^([1-9][0-9]{0,17})\.([A-Z]{3})$/D', $argument, $match)
            && in_array($match[2], ['USD', ...array_values(GoodmanGateways::CURRENCIES)], true)) {
            $this->beginExternalPrice($user, (int) $match[1], $match[2]);
        }
    }

    private function beginExternalPrice(int $user, int $course, string $currency = 'USD'): void
    {
        if (! $this->checkout || ! $this->getCourse($course)) {
            return;
        }
        $this->saveSession($user, ['type' => 'checkout_price', 'course' => $course, 'currency' => $currency]);
        $this->send($user, "Введите стоимость на сайте в {$currency}, например 29.90. Введите 0, чтобы убрать эту цену.", [
            [$this->button('❌ Отмена', "ext_course:{$course}")],
        ]);
    }

    private function saveExternalPrice(int $user, int $course, string $amount, string $currency): void
    {
        if (! $this->checkout || ! $this->getCourse($course)) {
            return;
        }
        $cents = GoodmanCheckout::cents($amount);
        if ($cents === null || ($currency === 'USD' && $cents > 0 && $cents < 50)) {
            $this->send($user, $currency === 'USD' ? 'Введите стоимость от 0.50 USD или 0.' : "Введите положительную стоимость в {$currency} или 0.");

            return;
        }
        $this->checkout->setPrice($course, $cents, $currency);
        $this->externalCourse($user, $course);
    }

    private function externalState(string $state): string
    {
        return match ($state) {
            'paid' => 'оплачен',
            'refunded' => 'возврат подтверждён',
            'revoked' => 'доступ отозван',
            'expired' => 'срок счёта истёк',
            'rejected' => 'перевод не подтверждён',
            default => 'ожидает оплаты',
        };
    }

    private function externalOrders(int $user, int $course, int $page): void
    {
        if (! $this->checkout || ! $this->getCourse($course)) {
            return;
        }
        $limit = GoodmanConfig::PAGE + 1;
        $orders = $this->checkout->orders($course, $limit, $page * GoodmanConfig::PAGE);
        $buttons = [];
        foreach (array_slice($orders, 0, GoodmanConfig::PAGE) as $order) {
            $state = $order['state'] === 'pending' && $order['transfer_reference'] !== null
                ? 'перевод на проверке' : $this->externalState($order['state']);
            $label = match ($order['provider']) {
                'promo' => 'Промокод (100%)',
                default => GoodmanCheckout::PROVIDERS[$order['provider']],
            };
            $buttons[] = [$this->button("#{$order['id']} · {$label} · {$state}", "ext_order:{$order['id']}")];
        }
        $back = [$this->button('← Веб-продажи курса', "ext_course:{$course}")];
        $this->send($user, $orders ? 'Заказы с сайта' : 'На этой странице пока нет заказов.',
            $this->pages($user, $buttons, "ext_orders:{$course}.", $page, count($orders) === $limit, $back));
    }

    private function externalOrder(int $user, int $id, string $action): void
    {
        $order = $this->checkout?->order($id);
        if (! $order) {
            return;
        }
        $back = [$this->button('← К заказам', "ext_orders:{$order['course_id']}.0")];
        if ($action === 'ext_revoke' && $order['state'] === 'paid') {
            $this->send($user, "Отозвать доступ по заказу #{$id}? Возврат денег оформляется у платёжного провайдера.", [
                [$this->button('⚠️ Подтвердить отзыв', "ext_confirm:{$id}")], $back,
            ]);

            return;
        }
        if ($action === 'ext_confirm') {
            $this->transaction(function () use ($id): void {
                $revoked = $this->checkout->revoke($id);
                if ($revoked) {
                    $this->revokeExternalAccess($revoked, false);
                }
            });
            $order = $this->checkout->order($id);
        }
        if ($order['provider'] === 'manual' && $order['state'] === 'pending' && $order['transfer_reference'] !== null) {
            if (in_array($action, ['ext_manual_ok', 'ext_manual_no'], true)) {
                $approve = $action === 'ext_manual_ok';
                $message = $approve ? 'Вы проверили поступление указанной суммы у себя в банке?' : 'Отклонить этот перевод?';
                $confirm = $approve ? "ext_manual_paid:{$id}" : "ext_manual_reject:{$id}";
                $this->send($user, $message, [[$this->button('✅ Подтверждаю', $confirm)], $back]);

                return;
            }
            if (in_array($action, ['ext_manual_paid', 'ext_manual_reject'], true)) {
                $this->checkout->reviewTransfer($id, $action === 'ext_manual_paid');
                $order = $this->checkout->order($id);
            }
        }
        $payment = match ($order['provider']) {
            'test' => GoodmanCheckout::PROVIDERS['test'],
            'promo' => 'Промокод (100%)',
            default => GoodmanCheckout::PROVIDERS[$order['provider']].' · '.GoodmanCheckout::textAmount($order['cents']).' '.$order['currency'],
        };
        $text = "Заказ #{$id}\n{$order['course_title']}\n{$payment}\n".$this->externalState($order['state']);
        $text .= $order['claimed_by'] === null ? "\nДоступ ещё не активирован." : "\nTelegram ID покупателя: {$order['claimed_by']}";
        $buttons = $order['state'] === 'paid' ? [[$this->button('🚫 Отозвать доступ', "ext_revoke:{$id}")]] : [];
        if ($order['transfer_reference'] !== null) {
            $text .= "\nНомер перевода: ".$order['transfer_reference'];
            if ($order['state'] === 'pending') {
                $buttons[] = [$this->button('✅ Подтвердить перевод', "ext_manual_ok:{$id}"), $this->button('❌ Отклонить', "ext_manual_no:{$id}")];
            }
        }
        $this->send($user, $text, [...$buttons, $back]);
    }

    private function claimExternalOrder(int $user, string $code): void
    {
        $courseId = $this->transaction(function () use ($user, $code): ?int {
            $order = $this->checkout?->orderByCode($code);
            if (! $order || $order['state'] !== 'paid' || ($order['claimed_by'] !== null && $order['claimed_by'] !== $user)) {
                return null;
            }

            $course = $order['course_id'];
            if ($order['claimed_by'] === null) {
                $now = time();
                $existing = $this->access($user, $course);
                $start = max($now, $existing['expires_at'] ?? $now);
                $this->grant($user, $course, "external:{$order['id']}", $start, $order['days']);
                $this->checkout->recordClaim($order['id'], $user, $now);
                $this->enqueue('purchase', "external_purchase:{$order['id']}", $user, $course, $now);
            }

            return $course;
        });
        if ($courseId === null) {
            $this->send($user, $this->ui($user, 'claim_failed'), [
                    [$this->button($this->ui($user, 'support'), 'support')],
                ]);

            return;
        }
        $this->course($user, $courseId);
    }

    private function revokeExternalAccess(array $order, bool $refunded): void
    {
        if ($order['gift_id'] !== null) {
            $this->query('DELETE FROM goodman_access_grants WHERE {{store}} = store_id AND source = ?', ["gift:{$order['gift_id']}"]);
        }
        if ($order['claimed_by'] === null) {
            return;
        }
        $this->query('DELETE FROM goodman_access_grants WHERE {{store}} = store_id AND user_id = ? AND course_id = ? AND source = ?',
            [$order['claimed_by'], $order['course_id'], "external:{$order['id']}"]);
        if ($refunded) {
            $this->enqueue('refund', "external_refund:{$order['id']}", $order['claimed_by'], $order['course_id'], time());
        }
    }
}
