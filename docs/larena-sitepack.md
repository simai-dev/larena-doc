# Перенос larena-doc в Larena (SitePack)

`composer larena:sitepack` собирает `build_larena/larena-doc.sitepack.zip` — архив страниц сайта Larena
в штатном формате переноса (`larena/storage`, SitePack minor 2) — и отчёт `build_larena/report.json`.

- Одна страница на файл `content/ru/**.md`; папка — раздел (её `index.md`); дерево папок — дерево страниц.
- Корень — страница `/docs` (`--root-slug=` меняет адрес), заголовок — из корневого `section.json`.
- Текст — один блок `larena.text` с HTML (CommonMark + таблицы GitHub); Larena очищает его при показе; таблицы,
  код, списки и ссылки доходят до страницы без потерь (проверено на выпуске 1.7.123).
- Ссылки `/a/b/` → `/docs/a/b`; ненайденная попадает в `links_unresolved` отчёта.
- Заголовок `# …` страницы уходит в «Заголовок окна» (`seo_title`), если отличается от `title`.
- Не переносятся (в отчёте): `tags`, `profile`, `translation_key` (из него — постоянный id записи), `lang.json`,
  компоненты `smart/`, настройки вида `docara.json`.
- `--published` — страницы приходят опубликованными (импорт с `--publication=keep`).

Импорт в сайт Larena:

```bash
php artisan larena:storage:sitepack:import larena-doc.sitepack.zip --scope=<scope сайта> --actor=<администратор> --publication=keep --sync --add-missing
```

- `--add-missing` («добавить к страницам сайта») нужен почти всегда: мастер первого запуска сразу публикует
  главную страницу, и без этого режима импорт отказывает (`storage_sitepack_site_pages_not_empty`). Свои страницы
  сайта остаются как были. В админке это флажок в форме загрузки хранилища.
- Сайт должен пройти первый запуск: он создаёт дерево страниц, в которое встаёт архив.
- Страницы русские: `/docs` без приставки открывается, когда основной язык сайта — русский, иначе — `/ru/docs`.

Карта соответствия: Larena Specs
`docs/project-management/docara-on-larena/import-map.md`.

Проверка: `php tests/larena-sitepack-test.php` (входит в `composer docs:test`).
