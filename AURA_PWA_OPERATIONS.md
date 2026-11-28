# AURA PWA V1 — retragerea Service Worker

Pentru activare normală, `PWA_ENABLED=true` afișează instalarea PWA, iar Service Worker este înregistrat numai când setezi separat `PWA_WORKER_ENABLED=true`. Ambele flaguri sunt implicit `false`.

Procedura se aplică separat fiecărei origini unde PWA a fost activată, inclusiv DEV și LIVE. Menține HTTPS și endpointul public `/sw.js` pe aceeași origine și la același URL.

1. Configurează împreună `PWA_ENABLED=false`, `PWA_WORKER_ENABLED=false` și `PWA_WORKER_RETIREMENT=true`. Reîncarcă configurația aplicației prin mecanismul obișnuit al mediului, astfel încât noile răspunsuri HTML și `/sw.js` să folosească valorile actualizate.
2. Verifică răspunsurile publice. Paginile USER trebuie să includă `pwa.js` pentru cooperarea la retragere, dar să nu ofere controlul de instalare. `/sw.js` trebuie să rămână disponibil ca JavaScript valid, cu `Cache-Control: no-cache, no-store`, și să servească varianta cu `RETIRE=true`.
3. La următoarea pagină încărcată online, clientul caută o înregistrare existentă și solicită `registration.update()` fără a crea una nouă. Workerul de retragere se activează, șterge numai cache-urile AURA ale mediului curent, inclusiv versiunea activă, oprește fallbackul offline și execută `unregister()`. Documentele deja deschise pot rămâne temporar controlate. Nu forța reîncărcarea unui formular nesalvat.
4. Confirmă pe un dispozitiv cu PWA instalată anterior că înregistrarea dispare, cache-urile `aura-pwa-{mediu}-*` dispar, alte cache-uri rămân, iar navigarea online funcționează. Verifică și un dispozitiv revenit după o perioadă offline.

Păstrează `PWA_WORKER_RETIREMENT=true` și `/sw.js` disponibil cât timp există posibilitatea ca un client vechi să revină online. Nu există un interval fix care să dovedească retragerea tuturor dispozitivelor. Oprește modul de retragere doar după confirmarea că toate instalările vizate au primit workerul de retragere sau în cadrul unei decizii explicite de reactivare care tratează clienții încă vechi. Oprirea prematură poate lăsa un worker vechi instalat.

## Web Push V3 — activare și operare

Web Push este un canal al inboxului V2. `WEBPUSH_ENABLED=false` rămâne valoarea implicită; activarea necesită și `INTERNAL_NOTIFICATIONS_ENABLED=true`, `PWA_ENABLED=true`, `PWA_WORKER_ENABLED=true`, `PWA_WORKER_RETIREMENT=false`. Configurează separat originea HTTPS, baza de date, queue și VAPID pentru LOCAL, DEV și LIVE. Pe mobil, HTTP pe un IP LAN nu este un context securizat.

1. Instalează dependențele din `composer.lock` și aplică migrările incrementale `2026_11_28_155812_create_web_push_infrastructure.php` și `2026_11_28_162428_create_push_session_revocations_table.php` înainte de activarea codului. Ambele sunt deja aplicate în baza LOCAL la predarea V3. Nu folosi fresh/reset.
2. Verifică PHP curl, mbstring și OpenSSL cu generare EC/P-256. Pe Windows LOCAL, testele au folosit `$env:OPENSSL_CONF='C:\Program Files\Git\usr\ssl\openssl.cnf'`. Configurează un fișier OpenSSL valid în mediul proceselor PHP/worker; calea LOCAL nu se copiază pe alte servere.
3. Generează o singură pereche cu `php artisan webpush:generate-keys --write-env --no-interaction`. Comanda scrie în `.env`, nu afișează cheile și refuză suprascrierea. Completează securizat `WEBPUSH_VAPID_SUBJECT` (`mailto:` sau HTTPS) și `WEBPUSH_VAPID_KEY_ID`. Nu include secrete în Git, capturi sau loguri și nu genera chei la deploy.
4. Folosește queue asincronă existentă, de exemplu `QUEUE_CONNECTION=database`. Pregătește schedulerul la minut și workerul dedicat de mai jos; activează apoi `WEBPUSH_ENABLED=true` și reîncarcă configurația/procesele vizate prin procedura mediului. Un worker vechi păstrează configurația veche până la repornire.

```text
php artisan schedule:work --no-interaction
php artisan queue:work --queue=webpush --timeout=45 --tries=3 --sleep=1 --no-interaction
```

Comenzile se execută în terminale/procese separate. Nu dubla un scheduler deja activ. În DEV/LIVE folosește serviciul de scheduler și supravegherea proceselor existente. Schedulerul V2 rulează `notifications:process --sync`; V3 adaugă `webpush:process` la minut, cu loturi de 50. `retry_after` al conexiunii queue trebuie să depășească timeoutul workerului; configurația curentă este 90 secunde.

Pentru test controlat, fără procese permanente, `php artisan webpush:process --sync --no-interaction` procesează un lot și poate face transport real după configurare. Pentru mesaje interne rulează înainte `php artisan notifications:process --sync --no-interaction` când este necesar.

În Setări, utilizatorul apasă explicit activarea și păstrează pagina deschisă până la confirmarea Push a dispozitivului. Schedulerul și workerul trebuie să proceseze challenge-ul în cinci minute. Pe iOS/iPadOS se folosește instalarea de pe ecranul principal. Un worker V1 încă activ trebuie actualizat prin fluxul PWA existent înaintea activării Push.

În SUPER ADMIN, trimite prima campanie doar către propriul cont de test, cu canalul „Notificare internă + Web Push”. Jurnalul diferențiază pregătirea, așteptarea, acceptarea de serviciu și invalidarea; acceptarea nu dovedește afișarea sau citirea. Monitorizează pending/failed, erori VAPID, 429 și dispozitive expirate fără a înregistra endpointuri sau chei.

Rotația păstrează perechea veche în `WEBPUSH_PREVIOUS_KEYS` după key_id și configurează o pereche/key_id noi pentru activările viitoare. Procedura completă, matricea manuală pentru logout/schimbare cont, browser, badge și update se găsesc în [AURA_PWA_V3_IMPLEMENTATION.md](AURA_PWA_V3_IMPLEMENTATION.md), secțiunile 8–10. Livrarea reală pe dispozitive nu a fost executată în sesiunea de implementare.

## Oprirea Web Push V3

Oprește sau izolează workerul dedicat `webpush`, setează `WEBPUSH_ENABLED=false` și reîncarcă configurația și procesele persistente vizate. Servește în continuare `/sw.js` compatibil pentru clienții vechi. Nu folosi queue clear global; păstrează inboxul V2, schema și VAPID pentru diagnostic. Livrările pending expiră conform TTL; mesajele deja acceptate de serviciul Push pot apărea ulterior, cu text generic.

Pentru retragerea întregii PWA aplică procedura V1 de mai sus. Workerul de retirement V3 curăță și binding-ul opac Push, badge-ul și notificările locale AURA. Nu executa down migrations pe date active și nu șterge/roti automat cheile la rollback.
