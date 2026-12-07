# Kadam API —单一写入规则

## Current stable contract

- `kadam_api_debug` — единственная интерактивная страница записи в Kadam.
- `babe-geo-stop-watch.php` — единственный автоматический Kadam writer; запускается каждую минуту через `/etc/cron.d/babe-geo-stop` с `--apply`.
- Все остальные админ-страницы не пишут в Kadam.
- Rule stop geo: любой режим (`ON` или `LIMIT`) уходит в статус `LIMIT` и выключается в Kadam, когда клики за сегодня достигли лимита. Это дневная пауза, а не отключение: базовый режим в `site_buy_geo_overrides.state` не меняется. Режим `OFF` выключен всегда.
- UI geo: строки в лимите — светло-жёлтые (`table-warning`), бейдж `LIMIT` жёлтый, сортировка по кликам за сегодня по убыванию.
- Если Kadam/MyBid source error/partial — HOLD для записи; страница закупа показывает локальные данные из `clicks` и баннер `Kadam API недоступен`, но не падает.
- HTTP timeout внешних вызовов на странице закупа — 12s/5s, чтобы один недоступный провайдер не блокировал страницу.
- `site_buy_log.detail` — JSON; всегда использовать `kgc_log_detail()`.
- Перед изменением cron или live-правил сохранять `/etc/cron.d/babe-geo-stop` и соответствующую таблицу базы.

## 硬性规则

- Kadam API 的写入**只允许**通过 `menu.php?page=kadam_api_debug` 或 `publishers` 页的单一 WL 按钮 (`action=publisher_wl_apply`)。
- WL 按钮使用官方 campaign 字段 `sites: {mode: 0|1, list: [...]}`:
  - `mode=0` = Exclude/blacklist;
  - `mode=1` = Include/whitelist.
  - 写入前必须 `POST /campaigns/validate`，再 `PUT /campaigns/{id}/update`，之后读回 `GET /campaigns/{id}` 验证 `sites.mode/list`。
  - 这是全量 campaign update，会送 модерация；只在操作员明确按按钮时执行。
- `/stats/sites/block` 与 `/stats/sites/unblock` **不切换 WL/BL 模式**，只改 blacklist 列表，所以不再用于 вайтлист按钮。
- 任何 cron、guard、shell、Python、PHP 脚本都不得调用 Kadam 写入端点。
- 当前目标 РК：`948645`。没有操作员的明确命令，不改其他 campaign。
- 当前 GEO 基线：**все страны без IN**。变更 GEO 前必须做完整集合校验：`targeted`, `disabled`, `enabled` 三个集合逐一对比，不能只看数量。
- `pathIds` 是交替数组 `[130, countryId, 130, countryId, ...]`；`130` 是国家切片 ID，必须对每个国家重复。
- 只用 debug 页的 payload 模板管理：第一对象 `bids` 对所有非目标国家执行 `off`，第二对象对目标国家执行 `set` 固定 ставку。
- 未经操作员明确批准的改动不执行；每次改动前保存备份，改后读回验证。
- 禁止在同一轮里“顺手修”其他问题；每一步先报告，等确认。

## 允许的写入流程

1. 打开 `kadam_api_debug`。
2. 选择已确认的 payload preset。
3. 人工核对 `campaignIds`、`pathIds`、`action`、`bid`。
4. 勾选确认，发送。
5. 在页面的 `API response` 和 `site_buy_log` 中读回状态。

## 禁止

- `PUT /campaigns/{id}/update` 用于日常 GEO 管理（会进 модерация）；
- 后台脚本自动改 ставки/статус/geo；
- 未经授权清理或恢复别的 campaign；
- 把 `pathIds` 中重复的 `130` 当成错误。
