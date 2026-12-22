<?php

declare(strict_types=1);

namespace NovemberkindProdukte;

defined('ABSPATH') || exit;

/**
 * AJAX-Aktionen der Produktverwaltung. Jede Aktion prüft Nonce und Rechte.
 *
 * phpcs:disable WordPress.Security.NonceVerification.Missing -- in run() über authorize() geprüft
 */
final class Ajax
{
    public const NONCE = 'novemberkind_produkte';
    // Puffer für langsame Antworten der API; manche Hoster brechen PHP sonst schon nach 30 Sekunden ab
    private const SUGGESTION_TIME_LIMIT = 120;

    /**
     * AJAX-Aktionen mit den Rechten, die sie zusätzlich zu Plugin::CAPABILITY verlangen.
     *
     * @return array<string, string[]>
     */
    private static function actions(): array
    {
        return [
            'save'              => [],
            'upload'            => ['upload_files'],
            'preview'           => [],
            'suggest'           => [],
            'save_campaign'     => [],
            'end_campaign'      => [],
            'save_coupon'       => [Coupons::CAPABILITY],
            'toggle_coupon'     => [Coupons::CAPABILITY],
            'save_newsletter'   => [Newsletters::CAPABILITY],
            'test_newsletter'   => [Newsletters::CAPABILITY],
            'remove_subscriber' => [Newsletters::CAPABILITY],
            'save_absence'      => [],
            'end_absence'       => [],
            'delete_campaign'   => [],
            'delete_coupon'     => [Coupons::CAPABILITY],
            'delete_newsletter' => [Newsletters::CAPABILITY],
            'delete_absence'    => [],
            'save_news'         => [News::CAPABILITY],
            'delete_news'       => ['delete_posts'],
        ];
    }

    /**
     * Meldet alle AJAX-Aktionen an; alle verlangen eine Anmeldung.
     */
    public function register(): void
    {
        foreach (self::actions() as $action => $caps) {
            add_action('wp_ajax_novemberkind_produkte_' . $action, fn() => $this->run($action, $caps));
        }
    }

    /**
     * Prüft Nonce und Rechte und führt die Aktion aus. Eine Ausnahme, etwa von WooCommerce beim Speichern,
     * landet im Log; der Browser bekommt eine lesbare Meldung statt einer abgebrochenen Antwort.
     *
     * @param string[] $caps
     */
    private function run(string $action, array $caps): void
    {
        $this->authorize($caps);
        try {
            $this->{$action}();
        } catch (\Throwable $error) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Details für den Betrieb, die Nutzerin sieht eine allgemeine Meldung
            error_log(sprintf('novemberkind-produkte: AJAX %s: %s in %s:%d', $action, str_replace(["\r", "\n"], ' ', $error->getMessage()), $error->getFile(), $error->getLine()));
            wp_send_json_error(['message' => __('Das hat nicht geklappt. Bitte lade die Seite neu und versuche es noch einmal.', 'novemberkind-produkte')], 500);
        }
    }

    /**
     * @param string[] $caps
     */
    private function authorize(array $caps): void
    {
        if (!check_ajax_referer(self::NONCE, 'nonce', false)) {
            wp_send_json_error(['message' => __('Die Sitzung ist abgelaufen. Bitte lade die Seite neu.', 'novemberkind-produkte')], 403);
        }

        foreach ([Plugin::CAPABILITY, ...$caps] as $cap) {
            if (!current_user_can($cap)) {
                self::deny();
            }
        }
    }

    /**
     * Antwortet mit der Meldung eines Fehlers und, falls vorhanden, den Meldungen je Feld.
     */
    private static function fail(\WP_Error $error, int $status = 422): never
    {
        $fields = $error->get_error_data();
        $stock  = $error->get_error_data(ProductService::STOCK_CONFLICT);
        wp_send_json_error([
            'message' => $error->get_error_message(),
            'fields'  => is_array($fields) && $fields !== [] ? $fields : new \stdClass(),
        ] + (is_array($stock) ? ['stock' => $stock] : []), $status);
    }

    /**
     * Antwort für Formulare, nach denen die Liste des Bereichs mit einer Meldung erscheint.
     * Ein Fehler geht mit seinen Meldungen je Feld zurück an das Formular.
     *
     * @param array<string, mixed>|\WP_Error          $result
     * @param callable(array<string, mixed>): string $message
     */
    private static function back_to_list(array|\WP_Error $result, string $url, callable $message): never
    {
        if (is_wp_error($result)) {
            self::fail($result);
        }
        wp_send_json_success(['id' => $result['id'] ?? 0, 'url' => $url, 'message' => $message($result)]);
    }

    private static function deny(): never
    {
        wp_send_json_error(['message' => __('Dafür fehlen dir die Berechtigungen.', 'novemberkind-produkte')], 403);
    }

    /**
     * Meldung mit Datum und Uhrzeit, z. B. „… am 01.10.2026 um 18:00 Uhr …“.
     *
     * @param string $message Text mit %1$s für das Datum und %2$s für die Uhrzeit
     */
    private static function at(string $message, int $timestamp): string
    {
        return sprintf($message, Time::format('d.m.Y', $timestamp), Time::format('H:i', $timestamp));
    }

    /**
     * Produktart aus dem Formular; eine unbekannte beendet die Anfrage.
     */
    private static function requested_type(): ProductType
    {
        $type = ProductType::get(sanitize_key(Input::value($_POST, 'type')));
        if (!$type) {
            wp_send_json_error(['message' => __('Unbekannte Produktart.', 'novemberkind-produkte')], 400);
        }

        return $type;
    }

    /**
     * Speichert das Produktformular und antwortet mit dem neuen Stand für die Seite.
     */
    private function save(): void
    {
        $product_id = Input::id($_POST, 'product_id');
        if ($product_id && !current_user_can('edit_post', $product_id)) {
            self::deny();
        }
        $type = self::requested_type();
        // Derselbe Wert, den ProductService speichert, damit die Prüfung nicht an einer anderen Lesart vorbeigeht
        if (!in_array(Input::choice($_POST, 'status', [...ProductService::STATUSES, 'keep'], 'draft'), ['draft', 'keep'], true) && !current_user_can('publish_products')) {
            wp_send_json_error(['message' => __('Du darfst Produkte nur als Entwurf speichern.', 'novemberkind-produkte')], 403);
        }

        $result = (new ProductService())->save($type, $_POST, $product_id);
        if (is_wp_error($result)) {
            self::fail($result);
        }

        wp_send_json_success([
            'id'      => $result->get_id(),
            // WordPress speichert den Namen mit Entitäten wie &amp;, das Skript zeigt ihn als Text
            'name'    => wp_specialchars_decode($result->get_name(), ENT_QUOTES),
            'status'  => $result->get_status(),
            'message' => match ($result->get_status()) {
                'publish' => __('Gespeichert. Das Produkt ist jetzt im Shop zu sehen.', 'novemberkind-produkte'),
                /* translators: 1: Datum, 2: Uhrzeit */
                'future'  => self::at(__('Gespeichert. Das Produkt geht am %1$s um %2$s Uhr online.', 'novemberkind-produkte'), (int) $result->get_date_created()?->getTimestamp()),
                default   => self::kept_message($result->get_status()),
            },
            'viewUrl' => get_permalink($result->get_id()),
            'backups' => (new Backups())->summary($result->get_id()),
            'stock'   => ProductService::stock_state($result),
        ]);
    }

    /**
     * Meldung nach dem Speichern als Entwurf oder mit beibehaltenem Status wie „Privat“.
     */
    private static function kept_message(string $status): string
    {
        $label = Html::kept_status_label($status);

        /* translators: %s: Status, z. B. Privat */
        return $label === null ? __('Als Entwurf gespeichert.', 'novemberkind-produkte') : sprintf(__('Gespeichert. Der Status bleibt „%s“.', 'novemberkind-produkte'), $label);
    }

    /**
     * Beschreibung aus der Vorlage zu den aktuellen Formularwerten, auch wenn noch nicht alles ausgefüllt ist.
     */
    private function preview(): void
    {
        $type      = self::requested_type();
        [$context] = $type->parse($_POST);
        wp_send_json_success(['html' => $type->description($context)]);
    }

    /**
     * Vorschlag von Claude für Titel, Beschreibung und Schlagwörter. Speichert nichts.
     */
    private function suggest(): void
    {
        $type = self::requested_type();
        if (function_exists('set_time_limit')) {
            set_time_limit(self::SUGGESTION_TIME_LIMIT);
        }

        $result = (new Suggestions())->suggest($type, $_POST);
        if (is_wp_error($result)) {
            self::fail($result, 502);
        }

        wp_send_json_success($result);
    }

    /**
     * Nimmt ein im Browser verkleinertes Foto an und legt es als WebP in der Mediathek ab.
     */
    private function upload(): void
    {
        if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
            wp_send_json_error(['message' => __('Es wurde kein Foto übertragen.', 'novemberkind-produkte')], 400);
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- wp_handle_upload prüft die Datei
        $result = (new ImageProcessor())->handle_upload($_FILES['file']);
        if (is_wp_error($result)) {
            wp_send_json_error([
                'message' => sprintf(
                    /* translators: %s: technische Fehlermeldung */
                    __('Das Foto konnte nicht gespeichert werden (%s).', 'novemberkind-produkte'),
                    $result->get_error_message()
                ),
            ], 500);
        }

        wp_send_json_success([
            'id'   => $result,
            'url'  => wp_get_attachment_image_url($result, 'woocommerce_thumbnail'),
            'full' => wp_get_attachment_image_url($result, 'full'),
        ]);
    }

    /**
     * Legt eine Rabattaktion an oder ändert sie.
     */
    private function save_campaign(): void
    {
        self::back_to_list((new Campaigns())->save($_POST, Input::id($_POST, 'id')), App::campaigns_url(), static fn(array $campaign): string => Campaigns::status($campaign) === 'running'
            ? __('Gespeichert. Die Aktion läuft, die Preise im Shop sind gesenkt.', 'novemberkind-produkte')
            /* translators: 1: Datum, 2: Uhrzeit */
            : self::at(__('Gespeichert. Die Aktion beginnt am %1$s um %2$s Uhr.', 'novemberkind-produkte'), $campaign['start']));
    }

    /**
     * Beendet eine laufende Aktion sofort oder sagt eine geplante ab.
     */
    private function end_campaign(): void
    {
        self::back_to_list((new Campaigns())->end(Input::id($_POST, 'id')), App::campaigns_url(), static fn(): string => __('Die Aktion ist beendet. Im Shop gelten wieder die normalen Preise.', 'novemberkind-produkte'));
    }

    /**
     * Legt einen Gutschein an oder ändert ihn.
     */
    private function save_coupon(): void
    {
        self::back_to_list((new Coupons())->save($_POST, Input::id($_POST, 'id')), App::coupons_url(), static fn(array $coupon): string => $coupon['active']
            /* translators: %s: Gutscheincode */
            ? sprintf(__('Gespeichert. Der Code %s ist im Shop einlösbar.', 'novemberkind-produkte'), $coupon['code'])
            : __('Gespeichert. Der Gutschein bleibt deaktiviert.', 'novemberkind-produkte'));
    }

    /**
     * Deaktiviert einen Gutschein oder aktiviert ihn wieder (`value` = on oder off).
     */
    private function toggle_coupon(): void
    {
        $active = Input::text($_POST, 'value') === 'on';
        self::back_to_list((new Coupons())->set_active(Input::id($_POST, 'id'), $active), App::coupons_url(), static fn(): string => $active
            ? __('Der Gutschein ist wieder einlösbar.', 'novemberkind-produkte')
            : __('Der Gutschein ist deaktiviert und im Shop nicht mehr einlösbar.', 'novemberkind-produkte'));
    }

    /**
     * Speichert eine Newsletter-Ausgabe, plant sie oder startet den Versand.
     */
    private function save_newsletter(): void
    {
        self::back_to_list((new Newsletters())->save($_POST, Input::id($_POST, 'id')), App::newsletter_url(), static fn(array $issue): string => match ($issue['status']) {
            'sending'   => sprintf(
                /* translators: %d: Anzahl der Empfänger */
                _n('Der Newsletter wird jetzt an %d Empfänger verschickt.', 'Der Newsletter wird jetzt an %d Empfänger verschickt.', $issue['recipients'], 'novemberkind-produkte'),
                $issue['recipients']
            ),
            /* translators: 1: Datum, 2: Uhrzeit */
            'scheduled' => self::at(__('Gespeichert. Der Newsletter geht am %1$s um %2$s Uhr raus.', 'novemberkind-produkte'), $issue['scheduled']),
            default     => __('Als Entwurf gespeichert.', 'novemberkind-produkte'),
        });
    }

    /**
     * Schickt den aktuellen Stand des Formulars an die Adresse aus dem Feld „Testmail an“ und merkt sie sich.
     */
    private function test_newsletter(): void
    {
        $user  = wp_get_current_user();
        $email = strtolower(trim(sanitize_email(wp_unslash(Input::value($_POST, 'test_email', Newsletters::test_email($user))))));
        if (!is_email($email)) {
            self::fail(Input::invalid(['test_email' => __('Bitte gib eine gültige E-Mail-Adresse ein.', 'novemberkind-produkte')]));
        }

        $result = (new Newsletters())->send_test($_POST, $email);
        if (is_wp_error($result)) {
            self::fail($result);
        }
        update_user_meta($user->ID, Newsletters::META_TEST_EMAIL, $email);

        /* translators: %s: E-Mail-Adresse */
        wp_send_json_success(['message' => sprintf(__('Die Testmail ist an %s unterwegs.', 'novemberkind-produkte'), $email)]);
    }

    /**
     * Trägt einen Abonnenten aus und löscht seine Adresse.
     */
    private function remove_subscriber(): void
    {
        if (!(new Subscribers())->remove(Input::id($_POST, 'id'))) {
            wp_send_json_error(['message' => __('Diese Adresse ist nicht mehr angemeldet.', 'novemberkind-produkte')], 422);
        }

        self::back_to_list([], App::newsletter_url('abonnenten'), static fn(): string => __('Ausgetragen. Die Adresse ist gelöscht.', 'novemberkind-produkte'));
    }

    /**
     * Legt eine Abwesenheit an oder ändert sie.
     */
    private function save_absence(): void
    {
        self::back_to_list((new Absences())->save($_POST, Input::id($_POST, 'id')), App::absences_url(), static fn(array $absence): string => Absences::status($absence) === 'running'
            ? __('Gespeichert. Der Hinweis ist jetzt im Shop zu sehen.', 'novemberkind-produkte')
            /* translators: 1: Datum, 2: Uhrzeit */
            : self::at(__('Gespeichert. Die Abwesenheit beginnt am %1$s um %2$s Uhr.', 'novemberkind-produkte'), $absence['start']));
    }

    /**
     * Beendet eine laufende Abwesenheit sofort oder sagt eine geplante ab.
     */
    private function end_absence(): void
    {
        self::back_to_list((new Absences())->end(Input::id($_POST, 'id')), App::absences_url(), static fn(): string => __('Die Abwesenheit ist beendet. Im Shop gelten wieder die normalen Lieferzeiten.', 'novemberkind-produkte'));
    }

    /**
     * Legt eine Neuigkeit an, ändert, plant oder veröffentlicht sie.
     */
    private function save_news(): void
    {
        $id = Input::id($_POST, 'id');
        if ($id && !current_user_can('edit_post', $id)) {
            self::deny();
        }
        if (!in_array(Input::choice($_POST, 'status', [...News::STATUSES, 'keep'], 'draft'), ['draft', 'keep'], true) && !current_user_can('publish_posts')) {
            wp_send_json_error(['message' => __('Du darfst Neuigkeiten nur als Entwurf speichern.', 'novemberkind-produkte')], 403);
        }

        self::back_to_list((new News())->save($_POST, $id), App::news_url(), static fn(array $news): string => match ($news['status']) {
            'publish' => __('Gespeichert. Die Neuigkeit ist jetzt im Shop zu sehen.', 'novemberkind-produkte'),
            /* translators: 1: Datum, 2: Uhrzeit */
            'future'  => self::at(__('Gespeichert. Die Neuigkeit erscheint am %1$s um %2$s Uhr.', 'novemberkind-produkte'), $news['date']),
            default   => self::kept_message($news['status']),
        });
    }

    /**
     * Legt eine Neuigkeit in den Papierkorb.
     */
    private function delete_news(): void
    {
        self::delete_entry((new News())->delete(...), App::news_url(), __('Die Neuigkeit liegt im Papierkorb.', 'novemberkind-produkte'));
    }

    /**
     * Löscht eine beendete Aktion.
     */
    private function delete_campaign(): void
    {
        self::delete_entry((new Campaigns())->delete(...), App::campaigns_url(), __('Die Aktion ist gelöscht.', 'novemberkind-produkte'));
    }

    /**
     * Legt einen deaktivierten oder abgelaufenen Gutschein in den Papierkorb.
     */
    private function delete_coupon(): void
    {
        self::delete_entry((new Coupons())->delete(...), App::coupons_url(), __('Der Gutschein ist gelöscht.', 'novemberkind-produkte'));
    }

    /**
     * Löscht einen Newsletter, der nicht gerade verschickt wird.
     */
    private function delete_newsletter(): void
    {
        self::delete_entry((new Newsletters())->delete(...), App::newsletter_url(), __('Der Newsletter ist gelöscht.', 'novemberkind-produkte'));
    }

    /**
     * Löscht eine beendete Abwesenheit.
     */
    private function delete_absence(): void
    {
        self::delete_entry((new Absences())->delete(...), App::absences_url(), __('Die Abwesenheit ist gelöscht.', 'novemberkind-produkte'));
    }

    /**
     * Prüft das Recht zum Löschen am Eintrag, löscht ihn und zeigt danach die Liste mit einer Meldung.
     *
     * @param callable(int): (true|\WP_Error) $delete
     */
    private static function delete_entry(callable $delete, string $url, string $message): never
    {
        $id = Input::id($_POST, 'id');
        if ($id && get_post($id) !== null && !current_user_can('delete_post', $id)) {
            self::deny();
        }
        $result = $delete($id);
        self::back_to_list(is_wp_error($result) ? $result : ['id' => $id], $url, static fn(): string => $message);
    }
}
