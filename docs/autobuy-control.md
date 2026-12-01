# Автозакуп FapaCRM — рабочая инструкция

Актуально на 2026-12-01. Репозиторий `/home/dagi/work/fapacrm-repo`, прод `/var/www/pornfluxx.ru/fapacrm/`, CRM: `https://pornfluxx.ru/fapacrm/`.

---

## 1. Что где находится

| Страница | Назначение |
|---|---|
| `menu.php?page=finance` | Главная таблица по всем доменам/РК: деньги, метрики, статус Kadam, кнопки ▶ activate / ⏸ pause / 🧪 test, журнал действий. |
| `menu.php?page=finance_geo&domain_id=<id>` | Результат алгоритма по домену: страны, ставки, CPC/CPM/EPM, уникальные посетители, JS, доход/расход, режим «Весь аккаунт». Ставка по стране редактируется и сохраняется AJAX. |
| `menu.php?page=finance_publishers&domain_id=<id>` | Отдельная страница качества паблишеров: клики Kadam, уникальные `click_id`, JS-события, показы, 10s+, views/user, сохраняемые критерии фильтра. |
| `menu.php?page=manual_bids` | Ручной ввод CPC по странам всего аккаунта: период, выбор РК, сортировка, EPM-фильтр, «Заполнить всех». CPC `0.0000` не сохраняется. |
| `menu.php?page=buy_console` | Только редирект на finance#buy (старые ссылки не сломаны). |

Меню: «💰 Финансы» → finance, «🌍 По гео» → GEO, «🎯 Паблишеры», «✍️ Ручные ставки».

---

## 2. Единый API и сервисы

`api_buy_console.php` — единственный бэкенд управления закупом. CSRF: поле `_csrf`; для POST нужен cookie jar (токен сессионный).

Основные действия:
- `list` — список 23 РК/status из Kadam одним запросом `POST /campaigns` (`perPage=500`), плюс деньги/клики из CRM;
- `log` — последние записи `crm_buy_actions`;
- `status`, `campaign_pause`, `campaign_activate`, `test_on`, `test_off`;
- `set_bid` — полная замена ставок для выбранных стран (`validate → PUT /campaigns/{id}/update → activate`, бэкап, аудит);
- `algorithm` / `save_algorithm` — чтение/сохранение пер-кампанейных настроек алгоритма;
- `mcp_report`, `account_geo`, `top_countries` — срезы MyBid/Kadam (только чтение);
- `apply_manual_bids` — применение вручную введённых CPC с модерацией;
- `publisher_filter_get`, `publisher_filter_save` — сохранённые критерии качества паблишеров.

Ключевые файлы:
- `lib/BuyControl.php` — Kadam v1 + аудит + status cache;
- `lib/BuySuggest.php` — формулы EPC/EPM/ads-per-user/CPC, группировка ручных ставок, агрегаты по стране;
- `lib/PublisherFilter.php` — критерии качества паблишеров;
- `lib/connectors/MyBidMcp.php` — MyBid MCP, диапазоны до 32 дней, страна/дата, токен из защищённого файла;
- `tools/kadam-buy-guard-v1.py` — автоматический гард расхода.

---

## 3. Таблицы и данные

CRM:
- `crm_buy_campaigns` — реестр 23 РК (`domain_id → campaign_id`), источник списка управлений;
- `crm_buy_actions` — единый аудит всех WRITE-действий (кто/что/domain/cid/before/after/result);
- `crm_buy_test_mode` — тестовый режим с TTL и `criteria_json` (max_spend, min_clicks, max_roi_pct, …);
- `crm_buy_algorithm_settings` — пороги гарда и коэффициенты: min_spend, max_loss_pct, coef_cpc, coef_epm, max_ads_per_user, top_countries_limit, retest_enabled;
- `crm_buy_status_cache` — кэш последнего статуса Kadam;
- `crm_publisher_filter` — сохранённые критерии качества паблишеров по домену.

На доменах:
- `db_<domain>.clicks` — трекерная запись: канонический `click_id` (нормализуется из `click_id`, `cid` или `c2` запроса), `c2` хранит raw query-параметр отдельно; `c1` — macrosId/site_id паблишера; `country`/`c3`, `cost`/`c4`, `js`, `revenue` — в той же строке клика;
- колонки обогащения в `clicks` (миграция `migrations/013_clicks_engagement.sql`): `js`, `page_views`, `land_views`, `watch10`, `watch_sec`. Все поведенческие метрики пишутся прямо в строку клика по `click_id`; отдельная таблица событий источником не является.

Источники:
- Kadam v1: `/campaigns`, `/campaigns/{id}`, `/stats/extended` (`pathIds:[130]` — страны), `/stats/sites` — паблишеры, `/campaigns/{id}/update`, `/campaigns/activate|pause`;
- MyBid MCP `run_report`: `money`, `impressions`, `clicks`, `cpc`, `cpm`; размеры `country`, `date`, `tag_id`; тег находится **по домену**, а не по общему `tag_name` в кроне;
- VibeMetrics: `human_visitors`, `depth`, `pageviews` — в `crm_finance_ticks`;
- Takoloco — только на 5 доменах, где есть зоны.

---

## 4. Метрики (как считается)

- **CPC** = `Spend Kadam / Клики Kadam`.
- **CPM** = `CPC × 1000` (как просил оператор; не «цена 1000 показов»).
- **EPM** = `доход / показы монетизации × 1000`.
- **Уник. посетители** = `COUNT(DISTINCT click_id)` после дедупликации `(c1, click_id)` в таблице `clicks`. Пустой ID не считается.
- **Уник. JS** = число уникальных `click_id` среди строк с `js=1`; это JS-подтверждённые посетители, отдельно от всех трекерных click_id.
- **JS %** = `Уник. JS / Уник. посетители × 100`; Kadam clicks не входят в знаменатель.
- **10s+** = уникальные `click_id` с `watch10=1`; **Views/user** = сумму `page_views` по дедуплицированным click_id разделить на уник. посетителей. Повторные строки одного click_id не размножают флаги и деньги.
- **ads/user** = `impressions / visitors` (защита от пережога: при превышении порога ставка режется вдвое).
- **Рекомендованная ставка** = `clamp(EPC / 2, 0.0001, maxBid)`, где `EPC = money / clicks`. В ручном режиме ставку вводит оператор; `0` = не сохранять.

`NaN` и «н/д» показываются честно, если знаменателя нет. Кэш MyBid 5 минут, Kadam — живой запрос.

---

## 5. Как пользоваться

### 5.1 Статус РК (finance)
1. Открыть `finance`, найти строку домена.
2. В колонке «Закуп» — живой бейдж Kadam и кнопки:
   - ▶ — активировать РК;
   - ⏸ — пауза;
   - 🧪 — тест 24 ч (гард не глушит), повторный клик снимает тест.
3. Всё пишется в «Журнал действий» под таблицей.

### 5.2 GEO по домену
1. `finance_geo&domain_id=57` (или другой домен).
2. Выбрать сортировку: по показам (по умолчанию), кликам Kadam, расходу, посетителям, JS.
3. В строке страны можно сразу поправить ставку — сохранение по AJAX при уходе с поля; на успех рамка зелёная, в журнале `gcMsg` — backup.
4. Режим «🌐 Весь аккаунт» — все страны с доходом за период, одна строка на страну, EPM-фильтр опционален, `0` = без фильтра.
5. Ссылка «🎯 Паблишеры» ведёт на отдельную страницу.

### 5.3 Паблишеры
1. `finance_publishers&domain_id=<id>`.
2. Заполнить критерии: мин. кликов Kadam, макс. ROI, мин. JS%, мин. 10s+, мин. views/user, «только BL», «скрывать провалившие» → **«💾 Сохранить критерии»**.
3. Строки, не прошедшие критерии, подсвечиваются и получают бейдж с причиной. Это фильтр качества, **не автоблок**.
4. Обновление — кнопка «⟳ Обновить».

### 5.4 Ручные ставки
1. `manual_bids`.
2. Выбрать период и РК; при необходимости EPM >.
3. Ввести CPC вручную или «Заполнить всех» (только заполняет форму, не сохраняет).
4. Сортировка: по показам/кликам/доходу/EPM.
5. «✅ Применить и на модерацию» → для всех строк с CPC > 0: validate → PUT /update → activate, бэкап, аудит. Строки с `0.0000` пропускаются.

### 5.5 Гард
`/root/kadam-buy-guard-v1.py` (cron каждую минуту):
- активная РК с `spend ≥ $0.20` и `ROI < 0` → пауза;
- на новый день → retest, если включён в настройках;
- при активном тесте пауза пропускается, пока не выполнены критерии;
- состояние: `/var/lib/kadam-buy-guard-v1.json`, лог `/var/log/kadam-buy-guard-v1.log`.

Пороги и тест читаются из БД, поэтому UI и гард не расходятся.

---

## 6. JS-трекинг

- `click.php` пишет клик в `clicks` и выставляет cookies `vf_click` (= click_id) и `vf_site` (= c1) перед редиректом на сайт.
- JS-сниппет (`site-tools/js-detect.js`) разрешает ID в порядке `click_id` URL → cookie `vf_click` → raw `c2`, а publisher macrosId берёт из `c1` URL/cookie `vf_site`. Не использовать landing `cid`: после редиректа `click.php` это внутренний автоинкрементный ID строки. События идут по каноническому `click_id`:
  - локально: `/js-event.php` на домене (например `https://velvetflux.click/js-event.php`);
  - централизованно для доменов без локального сайта: `https://pornfluxx.ru/js-event.php` (файл `js-event.php`, `domain_id` в теле).
- Оба приёмника обновляют **только** `clicks` по каноническому `click_id` **и** `c1=site_ref`, исключая внутренние `campaign_id='1'`: `js_ready → js=1`, `page_view → page_views++, land_views=max`, `video_watch10 → watch10=1, watch_sec=max`. Неизвестный ID или несовпавший macrosId возвращает 404. В `landing_events` ничего не пишется; её старые строки не участвуют в отчётах.
- Блок кода лежит в `ad_blocks` как `JS_detect`, маппинг `ad_block_pages(page_key='all')` обязателен.

---

## 7. Деплой, проверки, откат

- Пользователь `dagi` не может писать в прод и читать MySQL напрямую. Деплой — через `su -c`, пароль берётся из `/home/dagi/.config/dagi/root.pass` и никуда не печатается.
- Перед каждым изменением: бэкап файла в `/root/backup-*` и/или `mysqldump`; после — `php -l`, тесты, живой `curl`.
- Быстрая проверка:
  ```bash
  cd /home/dagi/work/fapacrm-repo
  php tests/BuySuggestTest.php && php tests/BuyControlTest.php && php tests/PublisherFilterTest.php
  python3 tools/kadam-buy-guard-v1.py --self-test
  curl -s -K /home/dagi/.config/dagi/fapacrm.curlrc -o /dev/null -w 'finance=%{http_code}\n' 'https://pornfluxx.ru/fapacrm/menu.php?page=finance'
  curl -s -K /home/dagi/.config/dagi/fapacrm.curlrc 'https://pornfluxx.ru/fapacrm/api_buy_console.php?action=account_geo&days=7' | python3 -c 'import sys,json;d=json.load(sys.stdin);print("countries",len(d["data"]["countries"] if "data" in d else d["countries"]))'
  ```
- Откат: вернуть файл из `/root/backup-<метка>/`, восстановить SQL-дамп, при необходимости вернуть старый гард из git. Все изменения закоммичены; `git log --oneline -30` — карта правок.

---

## 8. Известные ограничения

- `analfluxtube.ru` сейчас DNS → `169.58.162.156`, TCP 80/443 открыты, но HTTPS падает с `TLS alert: unrecognized name`, HTTP отдаёт пусто. На нашем сервере нет vhost/файлов этого домена. Колонки обогащения в `clicks`, гранты и центральный JS-приёмник подготовлены; живые метрики появятся, когда origin начнёт отдавать сайт.
- Publisher report: «Наш доход» — только прямо атрибутированный `clicks.revenue` по уникальному `(c1, click_id)`; без прямой атрибуции — `н/д`, доменный доход не распределяется. «Глубина сайта» берётся из VibeMetrics на уровне домена и не является метрикой macrosId.
- Реальные ставки в Kadam при проверках не менялись: WRITE-кнопки тестировались только на валидации/отклонении. Перед массовым применением — бэкап и решение оператора.
- MyBid не отдаёт доход по стране для всех доменов; где атрибуции нет, показывается «н/д», а не выдуманное число.
- Kadam country-срез округляет суммы до $0.01, поэтому итог по строкам может отличаться от general-итога РК.

---

## 9. Полезные факты

- Kadam `PUT /campaigns/{id}/bid` делает **merge**, поэтому все изменения ставок идут через `PUT /campaigns/{id}/update` после `POST /campaigns/validate`.
- Минимальная ставка Kadam `$0.0001`; `$0.00001` отвергается валидацией.
- Статусы Kadam: `0` пауза, `10` активна, `200` модерация, `140` проблема модерации; после update РК уходит в модерацию на несколько минут.
- `POST /campaigns` с `perPage=500` забирает все ~385 кампаний аккаунта одним запросом — это текущий способ get-списка.
- `filters.campaignId` у Kadam только одиночный, поэтому фильтрация по нашим 23 РК делается локально.
- CSRF в CRM — поле `_csrf`; curl-проверки POST требуют `-c/-b cookiejar`.
