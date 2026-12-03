# Автозакуп FapaCRM — рабочая инструкция

Актуально на 2026-12-01. Репозиторий `/home/dagi/work/fapacrm-repo`, прод `/var/www/pornfluxx.ru/fapacrm/`, CRM: `https://pornfluxx.ru/fapacrm/`.

---

## 1. Что где находится

| Страница | Назначение |
|---|---|
| `menu.php?page=finance` | Главная таблица по всем доменам/РК: деньги, метрики, статус Kadam, кнопки ▶ activate / ⏸ pause / 🧪 test, журнал действий. |
| `menu.php?page=finance_geo&domain_id=<id>&campaign_id=<cid>` | Одна РК, выбранное окно UTC+03, country-level Kadam/MyBid/clicks; ответы несут source freshness и shadow-only decision. |
| `menu.php?page=finance_publishers&domain_id=<id>&campaign_id=<cid>` | Одна РК и то же явное окно: Kadam `/stats/sites` + click_id-метрики по `(c1, click_id)`; глубина остаётся доменной. |
| `menu.php?page=manual_bids` | Ручной ввод CPC для явно выбранной РК, та же дата-граница и домен; account aggregate не используется для оценки выбранной кампании. CPC `0.0000` не сохраняется. |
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
- `crm_buy_test_mode` — тестовый режим с TTL; активный гард-порог использует только `max_spend` и фактические Kadam `min_clicks`;
- `crm_buy_algorithm_settings` — пороги/коэффициенты действующего алгоритма; не менять значения без решения оператора;
- `crm_buy_status_cache` — кэш последнего статуса Kadam;
- `crm_publisher_filter` — сохранённые критерии качества паблишеров по домену;
- `crm_buy_decision_ledger` / `crm_buy_outcome_ledger` — схема versioned decisions/outcomes из миграции `013`; миграция не применена и расписание shadow не включено.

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
1. `finance_geo&domain_id=<id>&campaign_id=<cid>`; данные и API-запросы привязаны к точной паре из реестра.
2. Указать `from` и `to` (inclusive для UI, внутри окно `[from,to_exclusive)`, timezone UTC+03); сортировка и account-view сохраняют этот диапазон.
3. Значение `SHADOW` — только версия `buy-heuristic-v1`, `applied_state=not_applied`; при неполном источнике показывается HOLD с reason code. Загрузка/сортировка не пишут ставки; отдельное ручное поле CPC — явная операторская запись через validate/update/readback.
4. Режим «🌐 Весь аккаунт» остаётся отдельным benchmark и не подменяет campaign statistics.
5. Ссылка «🎯 Паблишеры» сохраняет campaign и окно.

### 5.3 Паблишеры
1. `finance_publishers&domain_id=<id>&campaign_id=<cid>`; передаются тот же `from/to` и UTC+03, что в GEO.
2. Значения Kadam и click_id-метрики получают отдельные source status/fetched_at; глубина VibeMetrics не является publisher-сигналом.
3. Критерии сохраняются как фильтр качества, **не как автоблок**.
4. Обновление читает Kadam `/stats/sites` за выбранный диапазон и не меняет список площадок.

### 5.4 Ручные ставки
1. Открыть `manual_bids`; сначала выбрать live РК (или перейти из GEO с явными `domain_id/campaign_id`).
2. Указать то же окно UTC+03 (`from/to`); данные и `top_countries` API ограничены выбранной кампанией, не account агрегатом.
3. Ввести CPC вручную или «Заполнить всех» (только заполняет форму, не сохраняет).
4. Сортировка: по показам/кликам/доходу/EPM.
5. «✅ Применить и на модерацию» → для строк с CPC > 0: validate → PUT /update → activate, бэкап, аудит, readback. Строки с `0.0000` пропускаются.

### 5.5 Гард — repository vs production

`tools/kadam-buy-guard-v1.py` в репозитории:
- read-only по умолчанию; запись только с явным `--apply`, `--dry-run` всегда сильнее;
- spend и clicks берёт из Kadam `/stats/extended` campaign-total slice; `min_clicks` не подменяется impressions/views;
- GEO-рекомендация допускается только при исторической прибыли, а CPC должен быть строго ниже консервативной точки безубыточности `MyBid money / Kadam clicks`; равный или неизвестный порог = HOLD;
- revenue выбирается по бизнес-дню UTC+03; сравниваются все включённые revenue-коннекторы и их `last_run_at` не старше 10 минут. Сигнал допустим только при полном покрытии и domain↔campaign 1:1; missing/partial/stale/unattributed = HOLD;
- после ручного resume гард пропускает остаток того же дня, пока spend/revenue нельзя сравнить на одинаковом интервале;
- статус считается успешным только после Kadam readback; реальные действия и очистка test mode идут в `crm_buy_actions`.

Production inventory (read-only; cron-файлы не менялись): `/etc/cron.d/kadam-buy-guard` каждую минуту вызывает `/root/kadam-buy-guard.py`; при проверке его SHA `79ed8b…` содержал legacy `api.kadam.net/ads.*` вызовы, но не `crm_buy_actions` и не Kadam readback. `/etc/cron.d/kadam-v1-watch` каждые 5 минут вызывает `/root/kadam-buy-guard-v1.py --only=955006/951944` без `--apply`; root-копия не содержит `max_loss_usd` и audit. Не заменять legacy-writer и не включать v1-write до отдельного preflight, backup и точного целевого scope; `--only` само по себе не означает dry-run.

---

## 6. JS-трекинг

- `click.php` пишет клик в `clicks`, выставляет cookies `vf_click` (= канонический click_id из `c2`) и `vf_site` (= c1) перед редиректом на сайт, и дублирует `click_id/c1` в URL.
- JS-приёмник обновляет `clicks` через центральный `js-event.php`; для этого CRM-аккаунт `pma` должен иметь `UPDATE` на `db_<domain>.clicks` (для `db_babeporntube_ru` грант выдан 2026-12-03). Без гранта/api事件中回来 `{"ok":false,"error":"db"}`, глубина не считается.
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
- По прямому решению оператора нижняя граница пилотного коридора включительна: `0.0001 <= CPC <= 0.0002`.
- Статусы Kadam: `0` пауза, `10` активна, `200` модерация, `140` проблема модерации; после update РК уходит в модерацию на несколько минут.
- `POST /campaigns` с `perPage=500` забирает все ~385 кампаний аккаунта одним запросом — это текущий способ get-списка.
- `filters.campaignId` у Kadam только одиночный, поэтому фильтрация по нашим 23 РК делается локально.
- CSRF в CRM — поле `_csrf`; curl-проверки POST требуют `-c/-b cookiejar`.

---

## 10. Сайтовый движок закупки больше не управляет доменами

- Единственный источник управления закупкой — FapaCRM + `tools/kadam-buy-guard-v1.py`. Генераторы `pages/mvp_buy_gen.php` и `pages/buy_gen2.php` больше не встраивают `ads.campaigns.update`: функция обновления заменена на no-op с маркером `SITE_BUY_ENGINE_READ_ONLY`, а вызов на `apply` отключён.
- `pages/deploy/12_cron_seed.php` больше не ставит `apply=1` в опрос `campaign_851694`: страница остаётся только для чтения/отчёта.
- Все 23 развёрнутых файлов `/var/www/*/cmd/pages/campaign_851694.php` пропатчены и проверены: `SITE_BUY_ENGINE_READ_ONLY=23`, `ads.campaigns.update=0`, старый apply-вызов=`0`, `php -l` — 23/23 OK. Бэкап оригиналов и манифест с SHA-256: `/home/dagi/.hermes/backups/site-engine-readonly-20261202T085610Z/`.
- Проверка репозитория: `php tests/SiteEngineReadOnlyTest.php`. Откат развёрнутых файлов — `python3 tools/disable-site-buy-engine.py --rollback <manifest>`; инструмент и режимы dry-run/apply/verify/rollback лежат в репозитории.
- Старые ID в сайтовом файле (`878060/144900`) остаются историческим артефактом и не используются для управления; адресные коды и CRM-связка `948645` не менялись.
