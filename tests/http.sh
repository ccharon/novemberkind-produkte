#!/usr/bin/env bash
# HTTP-Tests der AJAX-Aktionen: als Shop-Manager anmelden, speichern, hochladen, Rechte prüfen.
set -uo pipefail

BASE=${BASE:-http://localhost:8888}
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
JAR=$TMP/cookies
failures=0

check() {
  if [ "$2" = "$3" ]; then echo "  ✓ $1"; else echo "  ✗ $1 (erwartet: $3, bekommen: $2)"; failures=$((failures + 1)); fi
}

ajax() {
  curl -s -b "$JAR" -o "$TMP/body" -w '%{http_code}' "$BASE/wp-admin/admin-ajax.php" "$@"
}

json() {
  python3 -c "import json,sys; d=json.load(open('$TMP/body')); print($1)" 2>/dev/null
}

echo
echo "HTTP"
APP=$BASE/produkte-verwalten

location() {
  curl -s -o /dev/null -w '%{redirect_url}' "$@"
}

manifest=$(curl -s -w '\n%{http_code} %{content_type}' "$APP/manifest.webmanifest")
check 'Manifest ohne Anmeldung abrufbar' "$(tail -1 <<<"$manifest")" '200 application/manifest+json; charset=utf-8'
check 'Manifest startet in der Produktverwaltung, ohne Browserleisten' "$(head -1 <<<"$manifest" | python3 -c "import json,sys; d=json.load(sys.stdin); print(d['start_url'], d['display'], d['short_name'], len(d['icons']))")" '/produkte-verwalten/ standalone Produkte 3'
for size in 180 192 512; do
  check "App-Icon ${size} px erreichbar" "$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "$BASE/wp-content/plugins/novemberkind-produkte/assets/icons/app-icon-$size.png")" '200 image/png'
done
check 'ohne Login zur Anmeldung' "$(location "$APP/neu/" | grep -c '/wp-login.php?redirect_to=.*produkte-verwalten%2Fneu')" 1
check 'ohne Login zur Anmeldung, Ziel ist die aufgerufene Aktion' "$(location "$APP/aktionen/12/" | grep -c 'redirect_to=.*produkte-verwalten%2Faktionen%2F12%2F')" 1

curl -s -c "$JAR" -b "$JAR" -o /dev/null "$BASE/wp-login.php"
check 'Shop-Manager landet nach Login in der Produktverwaltung' \
  "$(location -c "$JAR" -b "$JAR" -d 'log=shop&pwd=password&testcookie=1' "$BASE/wp-login.php")" "$APP/"

check 'Auswahl der Produktart zeigt 5 Arten' "$(curl -s -b "$JAR" "$APP/neu/" | grep -c 'class="nkp-type"')" 5
page=$(curl -s -b "$JAR" "$APP/neu/button/")
nonce=$(grep -oP 'var novemberkindConfig = .*?"nonce":"\K[a-f0-9]+' <<<"$page")
check 'Button-Formular lädt mit Nonce' "$([ -n "$nonce" ] && echo ja)" ja
check 'Schutz gegen Einbetten' "$(curl -s -b "$JAR" -D - -o /dev/null "$APP/neu/button/" | grep -ci '^x-frame-options: sameorigin')" 1
check 'Seite verweist auf Manifest und Apple-Icon' "$(grep -cE 'rel="manifest"|rel="apple-touch-icon"|apple-mobile-web-app-capable' <<<"$page")" 3
check 'ohne WordPress-Oberfläche' "$(grep -c 'id="wpadminbar"' <<<"$page")" 0
check 'unbekannte Produktart liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/neu/tasse/")" 404
overview=$(curl -s -b "$JAR" "$APP/")
check 'Übersicht nach Kategorien' "$(grep -oP 'class="nkp-group__title">\K[^<]+' <<<"$overview" | paste -sd,)" 'Buttons,Karten,magnetische Lesezeichen,Originalzeichnungen,Sticker,Tassen'

card_id=$(bin/wp post list --post_type=product --title='Karte: Rubie Weltentdeckerin' --format=ids)
check 'Karte bearbeiten lädt mit Format' "$(curl -s -b "$JAR" "$APP/$card_id/" | grep -cE "name=\"format\" value=\"quer\" +checked")" 1
mug_id=$(bin/wp post list --post_type=product --title='Tasse: Inga und Lisa' --format=ids)
check 'Produkt ohne Vorlage öffnet WooCommerce' "$(location -b "$JAR" "$APP/$mug_id/" | grep -c "post.php?post=$mug_id&action=edit")" 1
check 'unbekanntes Produkt liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/999999/")" 404
check 'unbekannte Unterseite liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/gibt-es-nicht/")" 404
check 'unbekannte Unterseite ohne Login zur Anmeldung mit der Übersicht als Ziel' "$(location "$APP/gibt-es-nicht/" | grep -c 'redirect_to=.*produkte-verwalten%2F$')" 1
check 'Adresse mit Zeilenumbruch am Ende liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/?novemberkind_produkte=/$card_id%0A")" 404
check 'Liste statt Adresse liefert 404 ohne PHP-Warnung' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$BASE/?novemberkind_produkte[]=x")" 404
check 'fremder Host im Pfad führt nicht weg' "$(location "$APP//evil.example/" | grep -c 'redirect_to=http%3A%2F%2Flocalhost%3A8888%2Fprodukte-verwalten%2F$')" 1
check 'Zeilenumbruch im Pfad setzt keine Kopfzeile' "$(curl -s -D - -o /dev/null "$APP/neu/card%0D%0ASet-Cookie:nkp=1/" | grep -ci '^set-cookie: nkp')" 0
check 'Menüeintrag im Backend leitet weiter' "$(location -b "$JAR" "$BASE/wp-admin/admin.php?page=novemberkind-produkte")" "$APP/"

ADMIN_JAR=$TMP/admin-cookies
curl -s -c "$ADMIN_JAR" -b "$ADMIN_JAR" -o /dev/null "$BASE/wp-login.php"
check 'Administrator landet nach Login im Backend' \
  "$(location -c "$ADMIN_JAR" -b "$ADMIN_JAR" -d 'log=admin&pwd=password&testcookie=1' "$BASE/wp-login.php")" "$BASE/wp-admin/"
check 'Textvorschlag für die Datenschutzerklärung' "$(curl -s -b "$ADMIN_JAR" "$BASE/wp-admin/options-privacy.php?tab=policyguide" | grep -c 'Double-Opt-In')" 1

bin/wp user get kunde >/dev/null 2>&1 || bin/wp user create kunde kunde@example.org --role=customer --user_pass=password >/dev/null
CUSTOMER_JAR=$TMP/customer-cookies
curl -s -c "$CUSTOMER_JAR" -b "$CUSTOMER_JAR" -o /dev/null "$BASE/wp-login.php"
curl -s -c "$CUSTOMER_JAR" -b "$CUSTOMER_JAR" -o /dev/null -d 'log=kunde&pwd=password&testcookie=1' "$BASE/wp-login.php"
check 'Kunde bekommt keinen Zugang' "$(curl -s -b "$CUSTOMER_JAR" -o /dev/null -w '%{http_code}' "$APP/")" 403
bin/wp user delete kunde --yes >/dev/null

check 'Vorschau der Beschreibung' "$(ajax -d action=novemberkind_produkte_preview -d "nonce=$nonce" -d type=sticker --data-urlencode 'motif=Eule' -d finish=glaenzend -d width=7,5 -d height=6)" 200
check 'Vorschau enthält Motiv und Maße' "$(json "'Sticker Eule' in d['data']['html'] and 'Breite: 7,5 cm' in d['data']['html']")" True
check 'Vorschlag ohne Nonce abgelehnt' "$(ajax -d action=novemberkind_produkte_suggest -d type=card -d motif=x)" 403
check 'Speichern ohne Nonce abgelehnt' "$(ajax -d action=novemberkind_produkte_save -d type=card -d motif=x -d price=1)" 403
check 'unbekannte Produktart abgelehnt' "$(ajax -d action=novemberkind_produkte_save -d "nonce=$nonce" -d type=tasse -d motif=x)" 400
check 'Pflichtfehler liefert 422' "$(ajax -d action=novemberkind_produkte_save -d "nonce=$nonce" -d type=card -d motif= -d price=)" 422
check 'Fehlermeldungen für Motiv und Format' "$(json "sorted(k for k in d['data']['fields'] if k in ('motif','format'))")" "['format', 'motif']"

python3 -c "import zlib,struct
w,h=1600,1200
raw=b''.join(b'\x00'+bytes([176,85,58])*w for _ in range(h))
c=lambda t,d: struct.pack('>I',len(d))+t+d+struct.pack('>I',zlib.crc32(t+d))
open('$TMP/foto.png','wb').write(b'\x89PNG\r\n\x1a\n'+c(b'IHDR',struct.pack('>IIBBBBB',w,h,8,2,0,0,0))+c(b'IDAT',zlib.compress(raw))+c(b'IEND',b''))"
check 'Upload erfolgreich' "$(ajax -F action=novemberkind_produkte_upload -F "nonce=$nonce" -F "file=@$TMP/foto.png;type=image/png")" 200
image_id=$(json "d['data']['id']")
check 'Upload liefert WebP-Adresse' "$(json "d['data']['url'].endswith('.webp')")" True
check 'Upload ohne Datei abgelehnt' "$(ajax -F action=novemberkind_produkte_upload -F "nonce=$nonce")" 400

check 'Speichern erfolgreich' "$(ajax -d action=novemberkind_produkte_save -d "nonce=$nonce" -d type=card --data-urlencode 'motif=HTTP-Test' -d "sku=$(bin/wp eval 'echo NovemberkindProdukte\ShopData::next_sku();')" \
  -d format=hoch --data-urlencode 'price=2,50' -d stock=3 -d status=draft -d "image_id=$image_id")" 200
product_id=$(json "d['data']['id']")
check 'Meldung für Entwurf' "$(json "d['data']['message']")" 'Als Entwurf gespeichert.'

check 'Name nach Vorlage' "$(json "d['data']['name']")" 'Karte: HTTP-Test'
sku=$(bin/wp eval "echo wc_get_product($(json "d['data']['id']"))->get_sku();")

check 'Ändern erfolgreich' "$(ajax -d action=novemberkind_produkte_save -d "nonce=$nonce" -d type=card -d "product_id=$product_id" -d "sku=$sku" \
  --data-urlencode 'motif=HTTP-Test 2' -d format=quer -d price=3 -d status=publish -d "image_id=$image_id")" 200
check 'gleiche ID nach Ändern' "$(json "d['data']['id']")" "$product_id"
check 'Ändern mit falscher Produktart abgelehnt' "$(ajax -d action=novemberkind_produkte_save -d "nonce=$nonce" -d type=sticker -d "product_id=$product_id" \
  -d motif=x -d finish=matt -d width=1 -d height=1 -d price=1)" 422

backup_url=$(curl -s -b "$JAR" "$APP/$product_id/" | grep -oP 'href="\K[^"]*admin-post\.php\?action=novemberkind_produkte_backup[^"]*inline=0[^"]*' | head -1 | sed 's/&#038;/\&/g; s/&amp;/\&/g')
check 'Sicherung im Formular verlinkt' "$([ -n "$backup_url" ] && echo ja)" ja
check 'Sicherung herunterladen' "$(curl -s -b "$JAR" -o "$TMP/backup.json" -w '%{http_code}' "$backup_url")" 200
check 'Sicherung enthält den alten Namen' "$(python3 -c "import json; print(json.load(open('$TMP/backup.json'))['product']['name'])")" 'Karte: HTTP-Test'
check 'Sicherung ohne Nonce abgelehnt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$(sed 's/_wpnonce=[^&]*/_wpnonce=falsch/' <<<"$backup_url")")" 403
check 'Sicherung ohne Anmeldung nicht erreichbar' "$(curl -s -o /dev/null -w '%{http_code}' "$backup_url")" 400
bin/wp post list --post_type=novemberkind_backup --post_status=private --post_parent="$product_id" --format=ids | xargs -r bin/wp post delete --force >/dev/null
check 'Bestand inzwischen geändert: Fehler mit aktuellem Bestand' "$(ajax -d action=novemberkind_produkte_save -d "nonce=$nonce" -d type=card -d "product_id=$product_id" -d "sku=$sku" \
  -d motif=x -d format=quer -d price=3 -d stock=9 -d stock_original=7)/$(json "'stock' in d['data']['fields'], d['data']['stock']")" "422/True {'stock': ''}"
check 'Name mit & kommt lesbar zurück' "$(ajax -d action=novemberkind_produkte_save -d "nonce=$nonce" -d type=card -d "product_id=$product_id" -d "sku=$sku" \
  --data-urlencode 'motif=Tee & Kekse' -d format=quer -d price=3 -d stock=9 -d stock_original=)/$(json "d['data']['name'], d['data']['stock']['stock']")" '200/Karte: Tee & Kekse 9'
bin/wp post update "$product_id" --post_status=trash >/dev/null
check 'Produkt im Papierkorb: Formular liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/$product_id/")" 404
bin/wp post list --post_type=novemberkind_backup --post_status=private --post_parent="$product_id" --format=ids | xargs -r bin/wp post delete --force >/dev/null
for id in $product_id $image_id; do bin/wp post delete "$id" --force >/dev/null; done

shop_url=$(bin/wp eval 'echo wc_get_page_permalink("shop");')
check 'Link „Zum Shop“ zeigt auf die Shopseite von WooCommerce' "$(curl -s -b "$JAR" "$APP/" | grep -F -c "href=\"$shop_url\" target=\"_blank\"")" 1

# Rabattaktionen
check 'Aktionen: Liste lädt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/aktionen/")" 200
check 'Aktionen: Formular lädt mit Nonce' "$(curl -s -b "$JAR" "$APP/aktionen/neu/" | grep -c 'var novemberkindConfig = .*"nonce":"[a-f0-9]')" 1
check 'Aktionen: unbekannte Aktion liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/aktionen/999999/")" 404
check 'Aktionen: ohne Nonce abgelehnt' "$(ajax -d action=novemberkind_produkte_save_campaign -d nonce=falsch -d name=x)" 403
check 'Aktionen: Pflichtfehler liefert 422' "$(ajax -d action=novemberkind_produkte_save_campaign -d "nonce=$nonce" -d name=)" 422
# Ein einfaches Produkt, das gerade nicht reduziert ist, auch nicht durch eine von Hand angelegte Aktion
plain=$(bin/wp eval 'foreach (wc_get_products(["limit" => -1, "status" => "publish", "type" => "simple"]) as $p) { if (!$p->is_on_sale()) { echo $p->get_name(), "\t", get_permalink($p->get_id()); break; } }')
plain_name=${plain%%$'\t'*}
plain_url=${plain#*$'\t'}
# Ob die Karte eines Produkts in der Übersicht einen durchgestrichenen Preis zeigt
card_on_sale() {
  curl -s -b "$JAR" "$APP/" | awk -v name="data-name=\"$1\"" 'index($0, name) { found = 1 } found && /nkp-card__price/ { print (index($0, "<del") ? "ja" : "nein"); exit }'
}
today=$(bin/wp eval "echo \\NovemberkindProdukte\\Time::format('Y-m-d');")
tomorrow=$(bin/wp eval "echo \\NovemberkindProdukte\\Time::format('Y-m-d', time() + DAY_IN_SECONDS);")
check 'Aktionen: Speichern erfolgreich' "$(ajax -d action=novemberkind_produkte_save_campaign -d "nonce=$nonce" -d name=HTTP-Aktion -d percent=10 -d "start_date=$today" -d start_time=00:00 -d "end_date=$tomorrow" -d scope=all)" 200
campaign_id=$(grep -oP '"id":\K\d+' "$TMP/body")
check 'Aktionen: Übersicht zeigt den Aktionspreis durchgestrichen' "$(card_on_sale "$plain_name")" ja
check 'Aktionen: Produktseite im Shop zeigt den Aktionspreis' "$(curl -s "$plain_url" | grep -c '<del' | awk '$1 > 0 { print "ja" }')" ja
check 'Aktionen: Beenden erfolgreich' "$(ajax -d action=novemberkind_produkte_end_campaign -d "nonce=$nonce" -d "id=$campaign_id")" 200
check 'Aktionen: nach dem Ende wieder Normalpreis in der Übersicht' "$(card_on_sale "$plain_name")" nein
check 'Aktionen: beendete Aktion lässt sich nicht ändern' "$(ajax -d action=novemberkind_produkte_save_campaign -d "nonce=$nonce" -d "id=$campaign_id" -d name=x -d percent=5 -d "start_date=$today" -d start_time=00:00 -d "end_date=$tomorrow" -d scope=all)" 422
check 'Aktionen: Formular der beendeten Aktion bietet Löschen an' "$(curl -s -b "$JAR" "$APP/aktionen/$campaign_id/" | grep -c 'data-nkp-action="novemberkind_produkte_delete_campaign"')" 1
check 'Aktionen: Löschen ohne Nonce abgelehnt' "$(ajax -d action=novemberkind_produkte_delete_campaign -d nonce=falsch -d "id=$campaign_id")" 403
check 'Aktionen: Löschen erfolgreich' "$(ajax -d action=novemberkind_produkte_delete_campaign -d "nonce=$nonce" -d "id=$campaign_id")" 200
check 'Aktionen: gelöschte Aktion liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/aktionen/$campaign_id/")" 404

# Abwesenheit
check 'Abwesenheit: Liste lädt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/abwesenheit/")" 200
check 'Abwesenheit: Formular lädt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/abwesenheit/neu/")" 200
check 'Abwesenheit: unbekannte Abwesenheit liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/abwesenheit/999999/")" 404
check 'Abwesenheit: ohne Nonce abgelehnt' "$(ajax -d action=novemberkind_produkte_save_absence -d nonce=falsch -d start=now)" 403
check 'Abwesenheit: geplant ohne Datum liefert 422' "$(ajax -d action=novemberkind_produkte_save_absence -d "nonce=$nonce" -d start=later -d end=open)" 422
# Eine von Hand angelegte Abwesenheit würde sich überschneiden
if [ -z "$(bin/wp eval 'echo NovemberkindProdukte\Absences::current() ? 1 : "";')" ]; then
  check 'Abwesenheit: Speichern erfolgreich' "$(ajax -d action=novemberkind_produkte_save_absence -d "nonce=$nonce" -d start=now -d end=until -d "end_at_date=$tomorrow" -d end_at_time=10:00 --data-urlencode 'text=HTTP-Abwesenheit')" 200
  absence_id=$(grep -oP '"id":\K\d+' "$TMP/body")
  check 'Abwesenheit: Hinweis im Warenkorb' "$(curl -s "$BASE/cart/" | grep -c 'HTTP-Abwesenheit')" 1
  check 'Abwesenheit: Beenden erfolgreich' "$(ajax -d action=novemberkind_produkte_end_absence -d "nonce=$nonce" -d "id=$absence_id")" 200
  check 'Abwesenheit: nach dem Ende kein Hinweis im Warenkorb' "$(curl -s "$BASE/cart/" | grep -c 'HTTP-Abwesenheit')" 0
  check 'Abwesenheit: Löschen erfolgreich' "$(ajax -d action=novemberkind_produkte_delete_absence -d "nonce=$nonce" -d "id=$absence_id")" 200
  check 'Abwesenheit: gelöschte Abwesenheit liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/abwesenheit/$absence_id/")" 404
fi

# Gutscheine
check 'Gutscheine: Liste lädt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/gutscheine/")" 200
check 'Gutscheine: Formular lädt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/gutscheine/neu/")" 200
check 'Gutscheine: ohne Nonce abgelehnt' "$(ajax -d action=novemberkind_produkte_save_coupon -d nonce=falsch -d code=X)" 403
check 'Gutscheine: Pflichtfehler liefert 422' "$(ajax -d action=novemberkind_produkte_save_coupon -d "nonce=$nonce" -d code=)" 422
check 'Gutscheine: Speichern erfolgreich' "$(ajax -d action=novemberkind_produkte_save_coupon -d "nonce=$nonce" -d code=HTTP-TEST -d kind=percent -d percent=10)" 200
coupon_id=$(grep -oP '"id":\K\d+' "$TMP/body")
check 'Gutscheine: Deaktivieren erfolgreich' "$(ajax -d action=novemberkind_produkte_toggle_coupon -d "nonce=$nonce" -d "id=$coupon_id" -d value=off)" 200
check 'Gutscheine: Status Entwurf' "$(bin/wp post get "$coupon_id" --field=post_status)" draft
check 'Gutscheine: Löschen erfolgreich' "$(ajax -d action=novemberkind_produkte_delete_coupon -d "nonce=$nonce" -d "id=$coupon_id")" 200
check 'Gutscheine: gelöschter Gutschein im Papierkorb' "$(bin/wp post get "$coupon_id" --field=post_status)" trash
[ -n "$coupon_id" ] && bin/wp post delete "$coupon_id" --force >/dev/null

# Newsletter, Mails landen in Mailpit
MAILPIT=${MAILPIT:-http://localhost:8025}
curl -s -X DELETE "$MAILPIT/api/v1/messages" >/dev/null
# Text der neuesten Mail an eine Adresse, wartet kurz auf die Zustellung
mail_text() {
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    id=$(curl -s "$MAILPIT/api/v1/search?query=to:$1" | python3 -c "import json,sys; m=json.load(sys.stdin)['messages']; print(m[0]['ID'] if m else '')")
    if [ -n "$id" ]; then curl -s "$MAILPIT/api/v1/message/$id" | python3 -c "import json,sys; d=json.load(sys.stdin); print(d['Text'])"; return; fi
    sleep 1
  done
}
subscriber_status() {
  bin/wp eval "\$s = NovemberkindProdukte\Subscribers::find('$1'); echo \$s ? \$s['status'] : 'weg';"
}
# Inhalt wie aus dem Blockeditor
blocks() { printf 'blocks=<!-- wp:paragraph --><p>%s</p><!-- /wp:paragraph -->' "$1"; }
# Konto mit Produktrechten, aber ohne manage_woocommerce: kein Zugang zum Newsletter
bin/wp role create nkp_nur_produkte 'Nur Produkte' >/dev/null 2>&1
for cap in read edit_products upload_files; do bin/wp cap add nkp_nur_produkte "$cap" >/dev/null; done
bin/wp user get nurprodukte >/dev/null 2>&1 || bin/wp user create nurprodukte nurprodukte@example.org --role=nkp_nur_produkte --user_pass=password >/dev/null
LIMITED_JAR=$TMP/limited-cookies
curl -s -c "$LIMITED_JAR" -b "$LIMITED_JAR" -o /dev/null "$BASE/wp-login.php"
curl -s -c "$LIMITED_JAR" -b "$LIMITED_JAR" -o /dev/null -d 'log=nurprodukte&pwd=password&testcookie=1' "$BASE/wp-login.php"
check 'Newsletter-Seiten ohne manage_woocommerce gesperrt' "$(curl -s -b "$LIMITED_JAR" -o /dev/null -w '%{http_code}' "$APP/newsletter/")" 403
limited_nonce=$(curl -s -b "$LIMITED_JAR" "$APP/neu/button/" | grep -oP 'var novemberkindConfig = .*?"nonce":"\K[a-f0-9]+')
check 'Newsletter speichern ohne manage_woocommerce abgelehnt' "$(curl -s -b "$LIMITED_JAR" -o /dev/null -w '%{http_code}' -d action=novemberkind_produkte_save_newsletter -d "nonce=$limited_nonce" -d subject=x --data-urlencode "$(blocks x)" "$BASE/wp-admin/admin-ajax.php")" 403
check 'Newsletter löschen ohne manage_woocommerce abgelehnt' "$(curl -s -b "$LIMITED_JAR" -o /dev/null -w '%{http_code}' -d action=novemberkind_produkte_delete_newsletter -d "nonce=$limited_nonce" -d id=1 "$BASE/wp-admin/admin-ajax.php")" 403
check 'Neuigkeiten ohne edit_posts gesperrt' "$(curl -s -b "$LIMITED_JAR" -o /dev/null -w '%{http_code}' "$APP/neuigkeiten/")" 403
check 'Neuigkeit speichern ohne edit_posts abgelehnt' "$(curl -s -b "$LIMITED_JAR" -o /dev/null -w '%{http_code}' -d action=novemberkind_produkte_save_news -d "nonce=$limited_nonce" -d title=x --data-urlencode "$(blocks x)" "$BASE/wp-admin/admin-ajax.php")" 403
bin/wp user delete nurprodukte --yes >/dev/null
bin/wp role delete nkp_nur_produkte >/dev/null

# Neuigkeiten
check 'Neuigkeiten: Liste lädt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/neuigkeiten/")" 200
news_page=$(curl -s -b "$JAR" "$APP/neuigkeiten/neu/")
check 'Neuigkeiten: Formular mit Blockeditor' "$(grep -c 'data-nkp-block-source' <<<"$news_page")/$(grep -c 'assets/js/news-form.js' <<<"$news_page")/$(grep -c 'wp-includes/js/dist/block-editor' <<<"$news_page")" 1/1/1
check 'Neuigkeiten: Inhalt gesperrt, bis der Editor aufgebaut ist' "$(grep -c 'name="blocks"[^>]* disabled' <<<"$news_page")" 1
check 'Neuigkeiten: unbekannte Neuigkeit liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/neuigkeiten/999999/")" 404
check 'Neuigkeiten: ohne Nonce abgelehnt' "$(ajax -d action=novemberkind_produkte_save_news -d nonce=falsch -d title=x)" 403
check 'Neuigkeiten: Pflichtfehler am Feld' "$(ajax -d action=novemberkind_produkte_save_news -d "nonce=$nonce" -d title= -d status=draft)/$(json "sorted(d['data']['fields'])")" "422/['content', 'title']"
check 'Neuigkeiten: Online stellen erfolgreich' "$(ajax -d action=novemberkind_produkte_save_news -d "nonce=$nonce" -d title=HTTP-Neuigkeit --data-urlencode "$(blocks 'Frisch aus der Werkstatt')" -d status=publish)" 200
news_id=$(json "d['data']['id']")
check 'Neuigkeiten: Beitrag im Shop zu sehen' "$(curl -s "$(bin/wp post url "$news_id")" | grep -c 'Frisch aus der Werkstatt')" 1
check 'Neuigkeiten: Formular der Neuigkeit lädt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/neuigkeiten/$news_id/")" 200
bin/wp post update "$news_id" --post_content='<table><tr><td>1</td></tr></table>' >/dev/null
check 'Neuigkeiten: Beitrag mit Tabelle öffnet in WordPress' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code} %{redirect_url}' "$APP/neuigkeiten/$news_id/" | grep -c "^302 .*post.php?post=$news_id")" 1
check 'Neuigkeiten: Löschen erfolgreich' "$(ajax -d action=novemberkind_produkte_delete_news -d "nonce=$nonce" -d "id=$news_id")" 200
check 'Neuigkeiten: gelöschte Neuigkeit im Papierkorb' "$(bin/wp post get "$news_id" --field=post_status)" trash
bin/wp post delete "$news_id" --force >/dev/null

# Reste eines abgebrochenen Laufs
bin/wp eval 'foreach (["http-abo", "http-bot", "http-csv", "http-kasse", "http-voll", "http-a&b", "http-seite"] as $n) { $s = NovemberkindProdukte\Subscribers::find("$n@example.org"); $s && (new NovemberkindProdukte\Subscribers())->remove($s["id"]); }' >/dev/null
reset_signup_limits() {
  bin/wp transient list --search='novemberkind_produkte_signup_*' --fields=name --format=csv | tail -n +2 | xargs -r -n1 bin/wp transient delete >/dev/null
}
reset_signup_limits
check 'Newsletter: Liste lädt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/newsletter/")" 200
check 'Newsletter: Formular lädt' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/newsletter/neu/")" 200
form_page=$(curl -s -b "$JAR" "$APP/newsletter/neu/")
check 'Newsletter: Formular mit Blockeditor aus WordPress' "$(grep -c 'data-nkp-block-source' <<<"$form_page")/$(grep -c 'wp-includes/js/dist/block-editor' <<<"$form_page")/$(grep -c 'wp-includes/css/dist/block-editor/style' <<<"$form_page")" 1/1/1
check 'Newsletter: Inhalt gesperrt, bis der Editor aufgebaut ist' "$(grep -c 'name="blocks"[^>]* disabled' <<<"$form_page")" 1
check 'Newsletter: unbekannte Ausgabe liefert 404' "$(curl -s -b "$JAR" -o /dev/null -w '%{http_code}' "$APP/newsletter/999999/")" 404
check 'Newsletter: ohne Nonce abgelehnt' "$(ajax -d action=novemberkind_produkte_save_newsletter -d nonce=falsch -d subject=x)" 403
check 'Newsletter: Pflichtfehler liefert 422' "$(ajax -d action=novemberkind_produkte_save_newsletter -d "nonce=$nonce" -d subject=)" 422

signup=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -e "$BASE/kontakt/" -d action=novemberkind_produkte_newsletter_signup -d email=http-abo@example.org "$BASE/wp-admin/admin-post.php")
check 'Anmeldung leitet mit Rückmeldung zurück' "$signup" "302 $BASE/kontakt/?nkp-newsletter-status=ok#nkp-newsletter"
signup_page=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -d nkp_newsletter_signup=1 -d email=http-seite@example.org "$BASE/newsletter/?nkp-newsletter-status=busy")
check 'Anmeldung auf der eigenen Seite leitet ohne Referer dorthin zurück' "$signup_page/$(subscriber_status http-seite@example.org)" "302 $BASE/newsletter/?nkp-newsletter-status=ok#nkp-newsletter/pending"
done_page=$(curl -s "$BASE/newsletter/?nkp-newsletter-status=ok")
check 'nach der Anmeldung Rückmeldung statt Formular' "$(grep -c 'nkp-signup__message--ok' <<<"$done_page")/$(grep -c 'name="email"' <<<"$done_page")" 1/0
invalid_page=$(curl -s "$BASE/newsletter/?nkp-newsletter-status=invalid")
check 'Fehler über dem Formular' "$(grep -c 'role="alert">Bitte gib eine gültige E-Mail-Adresse ein.' <<<"$invalid_page")/$(grep -c 'name="email"' <<<"$invalid_page")" 1/1
check 'Anmeldung mit fremdem Host leitet zur Startseite' "$(location -H 'Host: fremd.example' -d nkp_newsletter_signup=1 -d email=http-seite@example.org "$BASE/newsletter/")" "$BASE/?nkp-newsletter-status=ok#nkp-newsletter"
bin/wp eval '$s = NovemberkindProdukte\Subscribers::find("http-seite@example.org"); $s && (new NovemberkindProdukte\Subscribers())->remove($s["id"]);' >/dev/null
bin/wp eval 'set_transient("novemberkind_produkte_signup_all", ["start" => time(), "count" => 999], 60);'
check 'Obergrenze erreicht: Anmeldung pausiert' "$(location -e "$BASE/kontakt/" -d action=novemberkind_produkte_newsletter_signup -d email=http-voll@example.org "$BASE/wp-admin/admin-post.php" | grep -o 'status=[a-z]*')/$(subscriber_status http-voll@example.org)" status=busy/weg
reset_signup_limits
curl -s -o /dev/null -d action=novemberkind_produkte_newsletter_signup --data-urlencode 'email=http-a&b@example.org' "$BASE/wp-admin/admin-post.php"
check 'Adresse mit & bleibt bei Besuchern unverändert' "$(bin/wp eval '$s = NovemberkindProdukte\Subscribers::find("http-a&b@example.org"); echo $s ? $s["email"] : "fehlt";')" 'http-a&b@example.org'
bin/wp eval '$s = NovemberkindProdukte\Subscribers::find("http-a&b@example.org"); $s && (new NovemberkindProdukte\Subscribers())->remove($s["id"]);' >/dev/null
curl -s -o /dev/null -d action=novemberkind_produkte_newsletter_signup -d email=http-bot@example.org -d nkp_website=spam "$BASE/wp-admin/admin-post.php"
curl -s -o /dev/null -d action=novemberkind_produkte_newsletter_signup -d 'email[]=http-liste@example.org' "$BASE/wp-admin/admin-post.php"
curl -s -o /dev/null "$BASE/?nkp-newsletter=abmelden&t[]=x"
check 'Listen statt Text erzeugen keine PHP-Warnung' "$(docker compose exec -T wordpress sh -c 'grep -c "Array to string" wp-content/debug.log 2>/dev/null || true' | tr -d '\r')" 0
check 'Bot mit ausgefülltem Feld wird nicht angemeldet' "$(subscriber_status http-bot@example.org)" weg
confirm_url=$(mail_text http-abo@example.org | grep -oE 'http[^ )]*nkp-newsletter=bestaetigen&t=[A-Za-z0-9]+' | head -1)
check 'Bestätigungsmail mit Link angekommen' "$([ -n "$confirm_url" ] && echo ja)" ja
headers=$(curl -s -D - -o /dev/null "$confirm_url")
check 'Bestätigungsseite ohne Skripte, Referer und Einbetten' "$(grep -ciE "^content-security-policy: default-src 'none'|^referrer-policy: no-referrer|^x-frame-options: sameorigin|^x-content-type-options: nosniff" <<<"$headers")" 4
check 'Aufruf des Links zeigt nur den Knopf' "$(curl -s "$confirm_url" | grep -c 'type="submit"')/$(subscriber_status http-abo@example.org)" 1/pending
check 'Knopf bestätigt die Anmeldung' "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$confirm_url")/$(subscriber_status http-abo@example.org)" 200/confirmed

bin/wp user meta delete shop _novemberkind_produkte_test_email >/dev/null 2>&1 || true
check 'Testmail erfolgreich' "$(ajax -d action=novemberkind_produkte_test_newsletter -d "nonce=$nonce" -d subject=HTTP-Test --data-urlencode "$(blocks 'Hallo')")" 200
check 'Testmail angekommen' "$(mail_text shop@example.org | grep -c 'Hallo')" 1
bin/wp user meta delete shop _novemberkind_produkte_test_email >/dev/null 2>&1 || true
check 'Feld „Testmail an“ mit der Adresse des Kontos' "$(curl -s -b "$JAR" "$APP/newsletter/neu/" | grep -c 'name="test_email"[^>]*value="shop@example.org"')" 1
check 'ungültiger Empfänger der Testmail liefert Fehler am Feld' "$(ajax -d action=novemberkind_produkte_test_newsletter -d "nonce=$nonce" -d subject=HTTP-Test -d test_email=keine-adresse --data-urlencode "$(blocks 'Hallo')")/$(grep -c '"test_email"' "$TMP/body")" 422/1
check 'Testmail an eine andere Adresse' "$(ajax -d action=novemberkind_produkte_test_newsletter -d "nonce=$nonce" -d subject=HTTP-Test -d test_email=Heike@Example.org --data-urlencode "$(blocks 'Hallo Heike')")/$(mail_text heike@example.org | grep -c 'Hallo Heike')" 200/1
check 'Formular merkt sich den Empfänger der Testmail' "$(curl -s -b "$JAR" "$APP/newsletter/neu/" | grep -c 'name="test_email"[^>]*value="heike@example.org"')" 1
bin/wp user meta delete shop _novemberkind_produkte_test_email >/dev/null
check 'Verschicken erfolgreich' "$(ajax -d action=novemberkind_produkte_save_newsletter -d "nonce=$nonce" -d subject=HTTP-Newsletter --data-urlencode "$(blocks 'Neuigkeiten')" -d send=now)" 200
issue_id=$(grep -oP '"id":\K\d+' "$TMP/body")
# Der Abstand zum letzten Päckchen soll einen zweiten Testlauf kurz danach nicht aufhalten
bin/wp option delete novemberkind_produkte_newsletter_last_batch >/dev/null 2>&1
bin/wp action-scheduler run --hooks=novemberkind_produkte_newsletter_batch --quiet >/dev/null 2>&1
check 'Newsletter angekommen' "$(mail_text http-abo@example.org | grep -c 'Neuigkeiten')" 1
message_id=$(curl -s "$MAILPIT/api/v1/search?query=to:http-abo@example.org%20subject:HTTP-Newsletter" | python3 -c "import json,sys; print(json.load(sys.stdin)['messages'][0]['ID'])")
unsubscribe_url=$(curl -s "$MAILPIT/api/v1/message/$message_id/headers" | python3 -c "import json,sys; print(json.load(sys.stdin)['List-Unsubscribe'][0].strip('<>'))")
check 'Ein-Klick-Abmeldung per Kopfzeile' "$(curl -s "$MAILPIT/api/v1/message/$message_id/headers" | python3 -c "import json,sys; print(json.load(sys.stdin)['List-Unsubscribe-Post'][0])")" 'List-Unsubscribe=One-Click'
check 'Newsletter als verschickt markiert' "$(bin/wp eval "echo NovemberkindProdukte\Newsletters::get($issue_id)['status'];")" sent
check 'Mailprogramm meldet per POST ab' "$(curl -s -o /dev/null -w '%{http_code}' -d 'List-Unsubscribe=One-Click' "$unsubscribe_url")/$(subscriber_status http-abo@example.org)" 200/weg
check 'Austragen einer unbekannten Adresse liefert 422' "$(ajax -d action=novemberkind_produkte_remove_subscriber -d "nonce=$nonce" -d id=999999)" 422
bin/wp eval '(new NovemberkindProdukte\Subscribers())->subscribe("http-csv@example.org", "form");' >/dev/null
bin/wp eval '$s = NovemberkindProdukte\Subscribers::find("http-csv@example.org"); (new NovemberkindProdukte\Subscribers())->confirm($s["token"]);' >/dev/null
csv_url=$(curl -s -b "$JAR" "$APP/newsletter/abonnenten/" | grep -oP 'href="\K[^"]*novemberkind_produkte_subscribers_csv[^"]*' | sed 's/&#038;/\&/g; s/&amp;/\&/g')
check 'CSV herunterladen' "$(curl -s -b "$JAR" "$csv_url" | grep -c 'http-csv@example.org')" 1
check 'CSV ohne Anmeldung nicht erreichbar' "$(curl -s -o /dev/null -w '%{http_code}' "$csv_url" | grep -c '^[45]')" 1
bin/wp eval '$s = NovemberkindProdukte\Subscribers::find("http-csv@example.org"); $s && (new NovemberkindProdukte\Subscribers())->remove($s["id"]);' >/dev/null

# Block-Kasse über die Store API, mit einem Produkt ohne Bestandsführung
STORE=$BASE/wp-json/wc/store/v1
STORE_JAR=$TMP/store-cookies
item=$(bin/wp eval 'foreach (wc_get_products(["limit" => -1, "status" => "publish", "type" => "simple"]) as $p) { if (!$p->managing_stock() && $p->is_purchasable()) { echo $p->get_id(); break; } }')
store_nonce=$(curl -s -c "$STORE_JAR" -b "$STORE_JAR" -D - -o /dev/null "$STORE/cart" | grep -i '^nonce:' | tr -d '\r' | cut -d' ' -f2)
curl -s -c "$STORE_JAR" -b "$STORE_JAR" -o /dev/null -H "Nonce: $store_nonce" -H 'Content-Type: application/json' -d "{\"id\":$item,\"quantity\":1}" "$STORE/cart/add-item"
address='{"first_name":"Test","last_name":"Kasse","address_1":"Weg 1","city":"Berlin","postcode":"10115","country":"DE","email":"http-kasse@example.org","phone":""}'
curl -s -c "$STORE_JAR" -b "$STORE_JAR" -o "$TMP/body" -H "Nonce: $store_nonce" -H 'Content-Type: application/json' \
  -d "{\"billing_address\":$address,\"shipping_address\":$address,\"payment_method\":\"bacs\",\"additional_fields\":{\"novemberkind-produkte/newsletter\":true}}" "$STORE/checkout"
order_id=$(json "d.get('order_id', '')")
check 'Haken an der Block-Kasse startet die Anmeldung' "$(subscriber_status http-kasse@example.org)" pending
bin/wp eval '$s = NovemberkindProdukte\Subscribers::find("http-kasse@example.org"); $s && (new NovemberkindProdukte\Subscribers())->remove($s["id"]);' >/dev/null
[ -n "$order_id" ] && bin/wp eval "wc_get_order($order_id)?->delete(true);" >/dev/null
check 'Newsletter: verschickter Newsletter gelöscht' "$(ajax -d action=novemberkind_produkte_delete_newsletter -d "nonce=$nonce" -d "id=$issue_id")" 200

echo
if [ "$failures" -eq 0 ]; then echo 'Alle HTTP-Tests bestanden.'; else echo "$failures HTTP-Test(s) fehlgeschlagen."; fi
exit $((failures > 0))
