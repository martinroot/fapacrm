# Текущее состояние — 2026-12-08

## Kadam

- Kadam API работал, но старый bearer стал недействителен (`success=false`, `invalid credentials`).
- Выдан новый токен, обновлены **46** строк `crm_cron_jobs` с ключом `bearer`; view `fapacrm.v_babe_kadam_bearer` отдаёт новый токен.
- Бэкап перед заменой: `/root/backup-crm-kadam-token-20261208T101038Z.sql`.
- Проверено: `/me`, `/campaigns/948645`, `/stats/extended/bids`, `/custom-reports/data` — `HTTP 200 / success=true`.
- Страница РК: `Kadam ok | MyBid today ok`, fallback не срабатывает.

## Страница закупа `campaign_851694`

- Есть fallback при недоступности Kadam/MyBid: локальные данные из `clicks`, баннер `Kadam API недоступен`.
- Добавлены `Расход CPC = clicks * bid` и `ROI CPC` как основной ROI; ROI Kadam остался в `title`.
- Внедрен статус `LIMIT`: гео рабочее, но на сегодня на паузе; строки `LIMIT` — светло-жёлтые, сортировка по кликам.
- Статусы цветятся только в колонке статуса; остальные ячейки строки закрашены по ROI.
- ROI-градиент: 10 пастельных красных шагов, белый на 0, 10 зелёных шагов, шаг 10%.
- Helper: `site-tools/roi-color.php`, тест `tests/SiteRoiGradientTest.php`.
- Коммиты: `69287ba` (CPC spend/ROI), `bf268d7` (ROI gradient), `14f43c3` (строки по ROI, статусы справа).

## MyBid статистика в админке babe

- В левом меню добавлен раздел `MyBid` → `📊 MyBid — сегодня`.
- Страница: `site-tools/admin-mybid-stats.php` → `cmd/pages/mybid_stats.php`.
- Данные: MyBid MCP `list_tags` + `run_report`, фильтр по выбранному `tag_id`, дата UTC+3.
- Показывает карточки денег/показов/кликов/CTR/CPM, таблицу форматов и таблицу слотов.
- По живым данным 2026-12-08 по `babeporntube.ru`:
  - `Inpage Push`: 2052 показа, 36 кликов, `$0.0503`;
  - `Popunder`: 146 показов, 0 кликов, `$0.0051`;
  - `Web Push`: 0 показов, `$0`;
  - в отчёте отсутствуют `banner` и `in_stream_ad` — ожидаемые форматы по тегу, но без показов.
- Расширен `site-tools/MyBidMcpSite.php`: методы `tags()`, `range()` с метриками `money, impressions, clicks, ctr, cpm, cpc`.
- Коммит: `ec64228`.

## Web Push

- Присланный воркер установлен в корень сайта: `/var/www/babeporntube.ru/qwr3u0.js`.
- Проверка: `https://babeporntube.ru/qwr3u0.js` → `HTTP 200`, `application/javascript`, 50 байт.
- Исходник в репозитории: `site-tools/webpush/qwr3u0.js`, коммит `22fc8c3`.
- На главной странице уже есть общий MyBid-код:
  `https://js.mbidadm.com/static/scripts.js` с `data-admpid="451024"`.
- `https://js.mbidpsh.com/ps/sw.js` тоже отдаёт `HTTP 200`.
- Несмотря на это, свежий отчёт MyBid по споту `2026081` показывает `0` показов.
- Through API не удалось получить ad code существующего спота: в MyBid MCP нет `get_spot_code`, а `find_publisher_spots` для текущего токена возвращает пусто.
- Дальше нужно проверить регистрацию и разрешение push в браузере либо настройки/активность спота в MyBid кабинете.

## Stats daily / countries

- `stats_daily` берёт доход из MyBid REST (тот же источник, что dashboard), поэтому по дням «Домен» показывает плюс.
- `stats_countries` до сих пор берёт доход только из локальной `clicks.revenue`, поэтому жирных плюсов по странам не видно.
- Свежая проверка за 2026-12-08:
  - MyBid MCP по странам: всего `$0.0586`, лидеры `GH $0.0326`, `VE $0.0126`, `PT $0.0044`;
  - локальная `clicks.revenue` по всем топ-странам = `$0`.
- План правки: в `site-tools/admin-stats-countries.php` подключить `MyBidMcpSite::range($tagId,$from,$to,['country'])`, перезаписать `revenue` по коду страны, при отсутствии MyBid показывать предупреждение и оставлять локальный fallback.
- Состояние: тест `tests/SiteStatsCountriesMyBidTest.php` создан, RED получен; фикс ещё не внедрён.

## Бэкапы и запушенные коммиты

```text
/root/backup-crm-kadam-token-20261208T101038Z.sql
/root/backup-babe-cpc-spend-20261208T195000Z
/root/backup-babe-roi-gradient-20261208T102712Z
/root/backup-babe-roi-rows-20261208T105417Z
/root/backup-babe-menu-mybid-20261208T114212Z.php
```

```text
69287ba  feat: show CPC-based spend and ROI on buy page
bf268d7  feat: pastel ROI gradient on buy table
14f43c3  fix: tint rows by ROI and keep status colors in status column
ec64228  feat: MyBid today stats with site and format breakdown
22fc8c3  feat: add MyBid Web Push service worker
```

## Финансы в центральной CRM (`pornfluxx.ru/fapacrm/menu.php?page=finance`)

- Причина пустой сводки: `/etc/cron.d/fapacrm-runner` отсутствует, `crm_finance_ticks` пуст с 2026-12-04, `crm_finance_daily` с 2026-12-05.
- По прямому решению Мартина cron не трогался; вместо этого добавлен live-fallback.
- `pages/finance.php` теперь при отсутствии центральных данных читает расход из `clicks.cost` БД сайтов и доход из MyBid MCP (`accountRange` с `tag_id`/`tag_name`), мапит домен→tag_id через `MyBidMcp::tagId()`.
- Fallback помечается баннером `finance_live_site_totals used`; управление РК не менялось.
- Заодно исправлен невалидный `DateTimeZone('UTC+03:00')` → `'+03:00'` при явной дате `d`.
- Проверка рендера: `fatal=no`, баннер есть, по babe видны `rev=0.060494`, `spend=0.1205`.
- Бэкап: `/root/backup-crm-finance-20261208T155623Z.php`.

## Открытые вопросы

- Починить `stats_countries` через MyBid MCP по странам.
- Выяснить, почему Web Push spot `2026081` не даёт показов, при установленном воркере.
- Проверить, почему `banner` и `in_stream_ad` не дают показов при активных спотах в MyBid.
- babestreamzone обновлялся по CPC/(MyBid текущая страница не переносилась), если нужна 1-в-1 — сделать отдельно.
