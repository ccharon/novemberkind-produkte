<?php

declare(strict_types=1);

namespace NovemberkindProdukte;

defined('ABSPATH') || exit;

/**
 * Bausteine, die mehrere Templates gleich ausgeben.
 */
final class Html
{
    /** Status aus der WordPress- oder WooCommerce-Maske, die das Formular beim Speichern beibehält. */
    public const KEPT_STATUSES = ['private', 'pending'];

    /**
     * Bezeichnung eines beibehaltenen Status, sonst null.
     */
    public static function kept_status_label(string $status): ?string
    {
        return match ($status) {
            'private' => __('Privat', 'novemberkind-produkte'),
            'pending' => __('Zur Prüfung', 'novemberkind-produkte'),
            default   => null,
        };
    }

    /**
     * Auswahl „bleibt wie bisher“ für einen Status aus der WordPress- oder WooCommerce-Maske.
     */
    public static function kept_status_choice(string $status): void
    {
        $label = self::kept_status_label($status);
        if ($label === null) {
            return;
        }
        printf(
            '<label class="nkp-choice"><input type="radio" name="status" value="keep" checked><span><strong>%s</strong> %s</span></label>',
            esc_html($label),
            esc_html__('Nicht im Shop sichtbar, eingestellt in der WordPress- oder WooCommerce-Maske', 'novemberkind-produkte')
        );
    }

    /**
     * Platz für die Fehlermeldung eines Feldes; das Skript füllt ihn mit der Meldung des Servers.
     */
    public static function field_error(string $field): void
    {
        printf('<span class="nkp-field__error" data-error-for="%s" hidden></span>', esc_attr($field));
    }

    /**
     * Zeitpunkt als Datum und Uhrzeit in zwei Feldern `<name>_date` und `<name>_time`, wie Input::datetime() sie liest.
     *
     * @param array{required?: bool, label?: string, class?: string, attributes?: array<string, string|bool>, error?: bool} $options
     *        label: Anfang der Bezeichnung für Screenreader, sonst `$legend`; attributes: weitere Attribute des fieldset,
     *        true für Attribute ohne Wert; error: Fehlerplatz im fieldset, sonst gibt ihn das Template selbst aus
     */
    public static function moment(string $name, string $legend, ?int $timestamp, string $default_time, array $options = []): void
    {
        $label      = $options['label'] ?? $legend;
        $attributes = '';
        foreach ($options['attributes'] ?? [] as $attribute => $value) {
            if ($value === true) {
                $attributes .= ' ' . esc_attr($attribute);
            } elseif ($value !== false) {
                $attributes .= sprintf(' %s="%s"', esc_attr($attribute), esc_attr($value));
            }
        }
        ?>
        <fieldset class="nkp-field nkp-moment<?php echo isset($options['class']) ? ' ' . esc_attr($options['class']) : ''; ?>"<?php echo $attributes; // phpcs:ignore WordPress.Security.EscapeOutput -- oben einzeln escapt ?>>
            <legend class="nkp-field__label"><?php echo esc_html($legend); ?></legend>
            <div class="nkp-moment__inputs">
                <input type="date" name="<?php echo esc_attr($name); ?>_date" <?php echo !empty($options['required']) ? 'required' : ''; ?>
                       value="<?php echo esc_attr($timestamp ? Time::format('Y-m-d', $timestamp) : ''); ?>"
                       aria-label="<?php echo esc_attr(sprintf(/* translators: %s: z. B. Beginn */ __('%s, Datum', 'novemberkind-produkte'), $label)); ?>">
                <input type="time" name="<?php echo esc_attr($name); ?>_time" step="60"
                       value="<?php echo esc_attr($timestamp ? Time::format('H:i', $timestamp) : $default_time); ?>"
                       aria-label="<?php echo esc_attr(sprintf(/* translators: %s: z. B. Beginn */ __('%s, Uhrzeit', 'novemberkind-produkte'), $label)); ?>">
            </div>
            <?php if ($options['error'] ?? true) : ?>
                <?php self::field_error($name); ?>
            <?php endif; ?>
        </fieldset>
        <?php
    }

    /**
     * Knopf „Löschen“ für ein Formular; forms.js fragt mit `$confirm` nach und ruft die AJAX-Aktion `$action` auf.
     */
    public static function delete_button(string $action, string $confirm): void
    {
        printf(
            '<button type="button" class="nkp-button nkp-button--secondary nkp-button--delete" data-nkp-action="%s" data-nkp-confirm="%s">%s</button>',
            esc_attr($action),
            esc_attr($confirm),
            esc_html__('Löschen', 'novemberkind-produkte')
        );
    }

    /**
     * Plakette mit Farbe und Text, z. B. für den Status einer Aktion.
     *
     * @param array{badge: string, label: string} $state
     */
    public static function badge(array $state): void
    {
        printf('<span class="nkp-badge nkp-badge--%s">%s</span>', esc_attr($state['badge']), esc_html($state['label']));
    }
}
