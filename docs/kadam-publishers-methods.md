# Kadam Advertiser API v1 — паблишеры (placement/site), шпаргалка

База: `https://partners.kadam.net/api/v1`. Auth: `Authorization: Bearer <advertiser API key>`.
Заголовок `User-Agent: curl/8.5.0` обязателен (иначе Cloudflare 1010/403 на python-клиенты).
Ответ: `{"success":true,"code":200,"data":...}`; ошибки читать из `data.msg`, HTTP часто 200/422.
Спека: `https://partners.kadam.net/api-doc/openapi.json?v=1.4.0`.

## Сущности

- Паблишер = **placement/site**, 16-значный `macrosId`. В трекере — `push.click.token1`.
- Перед write всегда сверять `click.token1 === row.macrosId` для того же Kadam campaign.
- Актуальный реестр — `fapacrm.crm_buy_campaigns` (`domain_id → campaign_id`, 23 РК). Старый пример маппинга `1290→955610`, `1291→966929`, `1292→966931` оставлен ниже только для истории push-схемы.
- `click.token2` = click ID у паблишера, `token3` = GEO.

## Методы

| Что | Метод | Тело / параметры |
|---|---|---|
| Список/поиск сайтов | `POST /stats/sites` | `{"page":1,"perPage":50,"filters":{"campaignIds":[ID],"view":"all"\|"blacklist","searchQuery":"SITE_ID"}}` |
| Заблокировать | `POST /stats/sites/block` | `{"campaignIds":[ID],"zones":["SITE_ID",...]}` |
| Разблокировать | `POST /stats/sites/unblock` | та же форма |
| Кампания целиком | `GET /campaigns/{id}` | readback статуса, что блок не задел таргет |
| Баланс | `GET /finances/balance` | — |

Лимиты на запрос: 100 кампаний, 500 zones, 2000 пар campaign×zone.
`view=blacklist` + `isInBlackList=true` — подтверждение блока. Пагинацию листать до `totalRows`; `hasNextPage=false` на урезанной первой странице не доказательство полного списка.

**Старые `ads.*` (`ads.stats.campaign.placement.get`, `ads.campaigns.update` с `black_list`) закрыты — HTTP 410. Не использовать.**

## Правило автоблеклиста (приказ владельца)

rolling **90 дней**, `clicks > 200` (строго), `SUM(cpc) > 0`, `ROI < 0%` (строго), считается отдельно по каждой паре:
`ROI = (SUM(click.rev) - SUM(click.cpc)) / SUM(click.cpc) * 100`.
Ровно 200 кликов и ровно 0% — не проходят. Минимум spend не добавлять.

## Процедура (порядок обязателен)

1. Writer-задача поднимается **только по явной команде оператора**, одна копия с локом; штатные cron.d без проверки не трогать. Legacy `auto/module19.php`, `module23.php` не пишут (старый API мёртв).
2. Для FapaCRM паблишер привязан к `clicks.c1 = macrosId`; канонический ID клика — `clicks.click_id` (raw query `c2` хранится отдельно). Для 90-дневного правила группируй по `campaign_id` и macrosId в MSK (`SET SESSION time_zone='+03:00'`); для CRM — `fapacrm.crm_buy_campaigns`.
3. Для каждого кандидата `POST /stats/sites` (`view=all`, точный `searchQuery`) → требуй `macrosId === token1`.
4. `POST /stats/sites/block` батчами ≤500 zones.
5. Readback: `POST /stats/sites` (`view=blacklist`) → `isInBlackList=true`. Только после этого upsert `push.black_list_ts` (`pub_name=macrosId`, `source_id`, tracker `camp_id`, `status_api=1`) — Source: badge BL в `page/all_pubs.php`.
6. Проверь эффект по факту: клики `click.token1=<zone>` подтверждённо продолжаются/остановились; HTTP 200 сам по себе ничего не доказывает.
7. Разблокировка — только по прямому приказу владельца, `POST /stats/sites/unblock` + readback, автоматической амнистии нет.

## Скрипт

`/home/dagi/work/fapacrm-repo/tools/kadam-publishers-v1.php` (прод: `/root/kadam-publishers-v1.php`) — PHP 8.3, без секретов в коде.

```
php kadam-publishers-v1.php --self-test
php kadam-publishers-v1.php --list --kadam=955610 --view=blacklist
php kadam-publishers-v1.php --list --kadam=955610 --query=1938819183573963
php kadam-publishers-v1.php --check --camp=1290 --kadam=955610
php kadam-publishers-v1.php --camp=1290 --kadam=955610            # dry-run
php kadam-publishers-v1.php --camp=1290 --kadam=955610 --apply    # write + readback
php kadam-publishers-v1.php --block --camp=1290 --kadam=955610 --zones=ID,ID --apply
php kadam-publishers-v1.php --unblock --camp=1290 --kadam=955610 --zones=ID,ID --apply
```

Токен: env `KADAM_BEARER` → `--token-file=PATH` → локальная CRM `fapacrm.crm_cron_jobs` (`connector='kadam_cost'`). БД: env/флаги `--db-host --db-user --db-pass --db-name` (для текущего контура — localhost/fapacrm; значения берутся из защищённого конфига). Лок: `/var/lock/kadam-publisher-blacklist-v1.lock`. Лог: `--log=/path`.

Без `--apply` все режимы только читают/печатают `DRY`. `--block` требует mapping `campaings.source_campaing_id == Kadam ID`; UI-отметка пишется только после API readback.

## Метрики паблишеров в FapaCRM

- `macrosId` Kadam сопоставляется только с `clicks.c1`; canonical tracker key — `clicks.click_id`, не raw `c2`.
- Наши метрики считаются из одной таблицы `db_<domain>.clicks`, сгруппированной и дедуплицированной по `(c1, click_id)`: уник. посетители = distinct valid ID; уник. JS = subset `js=1`; JS% = уник. JS / уник. посетители; 10s+ = уникальные ID с `watch10=1`; Views/user = `SUM(page_views) / уник. посетители`.
- Kadam clicks, impressions, spend, ROI, CPM и BL остаются значениями `/stats/sites`, не подменяются локальными счётчиками.
- `cost`/`revenue` повторных строк одного click_id не суммируются повторно. Паблишерский доход показывается только при прямом значении `clicks.revenue`; иначе `н/д`, без распределения дохода домена. VibeMetrics depth — доменная, не macrosId-атрибуция.
- JS endpoints обновляют запись по `click_id + c1`; несовпавший macrosId/неизвестный click_id возвращают 404. Детектор выбирает URL `click_id`, затем cookie `vf_click`, затем raw `c2`; URL `cid` игнорируется, потому что после редиректа это внутренний PK строки. События в `landing_events` не являются источником отчётных цифр.

## Ловушки

- `click.rev` (момент клика) и `postback_log.payout` (момент постбека) — разные деньги/время; в правиле блеклиста используется `click.rev`.
- Повторный поиск свежего блока через `searchQuery` может промахнуться — fallback: полное сканирование страниц `view=blacklist` с точным `macrosId`.
- Статус кампании `200` = перемодерация, но трафик может продолжаться; сайт-блок не трогает `countryTarget` и не вызывает full update.
- Не снимать BL автоматически по исчезновению кликов: после блока выборки нет.
