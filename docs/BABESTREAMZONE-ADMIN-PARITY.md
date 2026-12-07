# babestreamzone.ru — вёрстка/каталог + админка 1-в-1 с babeporntube.ru

## Scope and safety
- Работаем только в зоне edge-147: `/var/www/babestreamzone.ru`, его БД, `/etc/nginx/sites-enabled/babestreamzone.ru.conf` и защищённые админ-конфиги.
- Перед каждым изменением: read-only базовое состояние + backup + проверка отката.
- Секреты (пароли, токены, ключи) только в защищённых файлах, в репо и ответе не печатаем.

## Checklist
1. [x] Recon: vhost/document root, реальный движок, БД, HTTP-коды главной/каталога/видео, чем отличается от babeporntube.ru.
2. [x] Backup кода и БД babestreamzone.ru до правок.
3. [x] Починить вёрстку и каталог: подключить недостающие ассеты/шаблонные файлы, сохранить монетизацию, трекинг, конфиг и данные домена.
4. [x] Smoke: главная, каталог, категория, видео,/preview/ и media, отсутствие PHP-ошибок, корректный title/canonical/JSON-LD.
5. [x] Подготовить админку: `cmd/config.php`, DB user/grants, `v_babe_kadam_bearer`-аналог с правами только на NEW.DBE, htpasswd.
6. [x] Перенести страницы `cmd/menu.php` и `cmd/pages/*` 1-в-1 с babeporntube.ru, заменив только сайт-специфичные значения (домен, DB, campaign_id/tag_id, пути).
7. [x] Проверить Kadam/РК: идентификация campaign_id по реестру, read-only запросы, debug-страница, токен не выводится.
8. [x] Проверить таблицы и статистику: clicks, geo, publisher, finance, daily/countries/dashboard — страницы открываются и считают по БЕ本站.
9. [x] Запустить suite, зафиксировать изменения в этом файле, закоммитить и запушить.
10. [x] Финальный live smoke: все ссылки меню открываются без «Страница в разработке», 200, без fatal error.

## Rollback
- Бэкапы кода/БД складываются в `/root/backup-babestreamzone-<UTC>/`.
- Откат: восстановить файлы из бэкапа, восстановить БД из dump, проверить `nginx -t`, перезапустить php-fpm/nginx только при необходимости.

## Verification log
- Baseline: vhost/document root and own DB confirmed (`db_babestreamzone_ru`, domain id 59, template `d_bessporno`).
- Frontend: CSS referenced 6 missing Fancybox images under `/tpl/images/fancybox/`; copied/generated them from donor assets. After fix: 24/24 CSS assets return 200; `/`, `/gloryhole/`, `/video.php?video_id=12391` all HTTP 200, no fatal errors.
- Admin: copied `cmd/menu.php`, 38 admin pages, 6 `cmd/site-tools` helpers and root `site-tools` from babeporntube.ru; preserved site `cmd/config.user.php` and existing htpasswd.
- Site-specific adaptation: no `948645` left in copied admin; campaign id set to `951943` from `crm_buy_campaigns` for domain 59; `db_babeporntube_ru` replaced with `db_babestreamzone_ru`.
- DB: created `site_buy_settings`, `site_buy_log`, `site_buy_geo_overrides`, `finance_daily`; added missing `clicks.scroll_max`, `clicks.active_sec`, `clicks.liveness_score`; settings copied with `kadam_campaign_id=951943`; 249 geo rows initialized as `OFF` (no Kadam writes performed).
- Tokens: granted `SELECT` on `fapacrm.v_babe_kadam_bearer` and `fapacrm.v_babe_kadam_geolist` to `clone_babestreamzone_ru`; live view readback OK without printing token.
- Kadam: read-only `GET /campaigns/951943` through the site admin returned HTTP 200, success, status 10; campaign page shows `Kadam campaign 951943` and no degraded banner.
- Admin smoke: 41/41 menu pages HTTP 200, no fatal/parse/page errors.
- Tests: suite 66/66 PASS.
- Backups: `/root/backup-babestreamzone-20261207T174024Z`, `/root/backup-babestreamzone-admin-20261207T174217Z`, `/root/backup-babestreamzone-schema-20261207T174357Z`.
- Note: `mybid_tag_id=451024` inherited from the source site as part of 1-1 setup; if babestreamzone has a separate MyBid tag, replace it in `site_buy_settings` after operator confirmation.
