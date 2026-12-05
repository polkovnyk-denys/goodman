# Карта файлов

| Функция | Путь |
| --- | --- |
| Настройки Goodman | `config/goodman.php`, `.env.example` |
| Маршруты API | `routes/api.php`, совместимый маршрут `/goodman_bot.php` в `bootstrap/app.php` |
| Webhook Telegram, веб-касса и API данных | `app/Http/Controllers/Goodman` |
| Создание экземпляров основного и проектных ботов, меню продавцов | `app/Services/Goodman/GoodmanApplication.php`, `app/Services/Goodman/Platform` (`AuthorAccount.php`) |
| Курсы, уроки, локализация, Stars, доступ, кабинет ученика | `app/Services/Goodman/Bot` (`LearnerAccount.php`) |
| Раздел «Чат-бот» (настройки, сообщения, UTM, формы, промокоды, подарки, донаты) | `ChatBotAdministration.php`, `BotMessages.php`, `BotForms.php`, `PromoAdministration.php`, `GiftsAndDonations.php` в `app/Services/Goodman/Bot` |
| Поддержка, цепочки, рассылки и сообщества | `SupportDesk.php`, `CourseAutomation.php`, `TelegramCommunities.php` в `app/Services/Goodman/Bot` |
| Объявления платформы авторам | `app/Services/Goodman/Platform/AnnouncesToAuthors.php` |
| Сервисные уведомления об оплатах и регистрации продавцов | `app/Services/Goodman/Notifications/ServiceNotifications.php`, `goodman_service_notifications` |
| Провайдеры, заказы и проверка платежа | `app/Services/Goodman/Payments` |
| Адаптеры платёжных систем | `app/Services/Goodman/Payments/Gateways` |
| Хранилище, импорт и миграции | `app/Services/Goodman/Persistence`, `database/migrations/*goodman*` |
| Модели API чтения | `app/Models/Goodman` |
| Представление веб-кассы | `resources/views/goodman/checkout.blade.php` |
| Команды и планировщик | `app/Console/Commands/Goodman*.php`, `routes/console.php` |
| Тесты приложения | `tests/Feature/GoodmanTest.php` |
