<?php

declare(strict_types=1);

namespace NovemberkindProdukte;

defined('ABSPATH') || exit;

/**
 * Eine Produktart mit ihrer Vorlage aus includes/product-types.php.
 * Der „Kontext“ sind die Eingaben, aus denen Name und Beschreibung entstehen.
 */
final class ProductType
{
    public const META_TYPE = '_novemberkind_produkte_type';
    public const META_CONTEXT = '_novemberkind_produkte_context';
    public const META_CUSTOM_DESCRIPTION = '_novemberkind_produkte_custom_description';

    public const TECHNIQUES = ['Aquarell', 'Tusche', 'Bleistift', 'Buntstift', 'Mischtechnik'];

    // Im Shop genau genug für mm und Zoll, im Formular auf Millimeter gerundet
    private const SHOP_UNIT_DECIMALS = 4;
    private const FORM_DECIMALS = 2;

    /** @var array<string, self>|null */
    private static ?array $types = null;

    /**
     * @param array<string, mixed> $config
     */
    private function __construct(private string $key, private array $config)
    {
    }

    /**
     * Alle Produktarten aus includes/product-types.php, erweiterbar über den Filter `novemberkind_produkte_types`.
     *
     * @return array<string, self>
     */
    public static function all(): array
    {
        if (self::$types === null) {
            $config = (array) apply_filters('novemberkind_produkte_types', require __DIR__ . '/product-types.php');
            self::$types = [];
            foreach ($config as $key => $type) {
                self::$types[$key] = new self($key, $type);
            }
        }

        return self::$types;
    }

    /**
     * Produktart zu einem Schlüssel wie „button“.
     */
    public static function get(string $key): ?self
    {
        return self::all()[$key] ?? null;
    }

    /**
     * Erkennt die Produktart über die gespeicherte Art, bei älteren Produkten über Kategorie,
     * Produkttyp und Namensmuster. Das Namensmuster hält Sets wie „Sticker Set: …“ fern.
     */
    public static function detect(\WC_Product $product): ?self
    {
        $stored = self::get((string) $product->get_meta(self::META_TYPE));
        if ($stored) {
            return $stored;
        }

        $category_names = wp_list_pluck(wc_get_object_terms($product->get_id(), 'product_cat'), 'name');
        foreach (self::all() as $type) {
            $category = $type->config['category'];
            $prefix   = explode('%s', $type->config['name'], 2)[0];
            $type_matches = $product->get_type() === $type->config['product_type']
                || ($type->has_field('a4') && CardSizes::has_sizes($product));
            if (
                $type_matches
                && in_array(end($category), $category_names, true)
                && ($prefix === '' || str_starts_with($product->get_name(), $prefix))
            ) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Schlüssel der Produktart, z. B. „button“.
     */
    public function key(): string
    {
        return $this->key;
    }

    /**
     * Ob ein Foto eines der Rückseitenfotos ist (z. B. „Saugnapf-gross.webp“). Erkannt am Dateinamen,
     * auch mit der Endung „-1“, die WordPress bei doppelt hochgeladenen Dateien anhängt.
     */
    public function is_back_image(int $attachment_id): bool
    {
        $name = pathinfo((string) get_attached_file($attachment_id), PATHINFO_FILENAME);
        foreach ($this->config['variations']['options'] ?? [] as $option) {
            if (!empty($option['image']) && preg_match('/^' . preg_quote($option['image'], '/') . '(-\d+)?$/', $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rückseitenfotos aus der Mediathek, die bei jedem neuen Produkt dieser Art in der Galerie stehen.
     *
     * @return int[]
     */
    public function back_image_ids(): array
    {
        $ids = array_map(
            static fn(array $option): int => ShopData::attachment_id($option['image'] ?? ''),
            $this->config['variations']['options'] ?? []
        );

        return array_values(array_filter($ids));
    }

    /**
     * Rückseitenfotos eines bestehenden Produkts in seiner Reihenfolge. Hat es keine, die aus der Mediathek.
     *
     * @return int[]
     */
    public function back_images_of(\WC_Product $product): array
    {
        $existing = array_values(array_filter(
            array_map('intval', $product->get_gallery_image_ids()),
            fn(int $id): bool => $this->is_back_image($id)
        ));

        return $existing !== [] ? $existing : $this->back_image_ids();
    }

    /**
     * Name der Produktart für die Oberfläche.
     */
    public function label(): string
    {
        return $this->config['label'];
    }

    /**
     * Kurze Erklärung für die Auswahl der Produktart.
     */
    public function hint(): string
    {
        return $this->config['hint'];
    }

    /**
     * Ob die Produktart feste Varianten hat (Buttons mit Rückseiten).
     */
    public function is_variable(): bool
    {
        return $this->config['product_type'] === 'variable';
    }

    /**
     * Ob jedes Produkt ein Unikat ist (Originalzeichnungen).
     */
    public function is_unique(): bool
    {
        return !empty($this->config['unique']);
    }

    /**
     * Eingabefelder des Formulars zusätzlich zum Motiv, z. B. „format“ oder „size“.
     *
     * @return string[]
     */
    public function fields(): array
    {
        return $this->config['fields'];
    }

    /**
     * Ob das Formular dieser Produktart ein bestimmtes Eingabefeld hat.
     */
    public function has_field(string $field): bool
    {
        return in_array($field, $this->config['fields'], true);
    }

    /**
     * Ein Wert aus der Vorlage, z. B. „category“, oder null.
     *
     * @return mixed
     */
    public function config(string $key)
    {
        return $this->config[$key] ?? null;
    }

    /**
     * Produktname aus dem Motiv, z. B. „Button: Otter“.
     */
    public function product_name(string $motif): string
    {
        return sprintf($this->config['name'], $motif);
    }

    /**
     * Kurzbeschreibung aus dem Motiv.
     */
    public function short_description(string $motif): string
    {
        return sprintf($this->config['short_description'], $motif);
    }

    /**
     * Warenkorbtext (Germanized) aus dem Motiv, als HTML-Absatz.
     */
    public function cart_description(string $motif): string
    {
        return '<p>' . esc_html(sprintf($this->config['cart_description'], $motif)) . '</p>';
    }

    /**
     * Motiv aus einem Produktnamen, z. B. „Otter“ aus „Button: Otter“.
     */
    public function motif_from_name(string $name): string
    {
        [$prefix, $suffix] = explode('%s', $this->config['name'], 2) + ['', ''];
        if ($prefix !== '' && str_starts_with($name, $prefix)) {
            $name = substr($name, strlen($prefix));
        }
        if ($suffix !== '' && str_ends_with($name, $suffix)) {
            $name = substr($name, 0, -strlen($suffix));
        }

        return trim($name);
    }

    /**
     * Prüft die Formulareingaben.
     *
     * @param array<string, mixed> $input
     * @return array{0: array<string, string>, 1: array<string, string>} Kontext und Fehler je Feld
     */
    public function parse(array $input): array
    {
        $value   = static fn(string $key): string => Input::text($input, $key);
        $context = ['motif' => $value('motif')];
        $errors  = [];

        if ($context['motif'] === '') {
            $errors['motif'] = $this->is_unique()
                ? __('Bitte gib dem Bild einen Titel.', 'novemberkind-produkte')
                : __('Bitte gib den Namen des Motivs ein.', 'novemberkind-produkte');
        }

        foreach ($this->fields() as $field) {
            switch ($field) {
                case 'format':
                    $context['format'] = $value('format');
                    if (!in_array($context['format'], ['quer', 'hoch'], true)) {
                        $errors['format'] = __('Bitte wähle Hoch- oder Querformat.', 'novemberkind-produkte');
                    }
                    break;

                case 'finish':
                    $context['finish'] = $value('finish');
                    if (!in_array($context['finish'], ['matt', 'glaenzend'], true)) {
                        $errors['finish'] = __('Bitte wähle matt oder glänzend.', 'novemberkind-produkte');
                    }
                    break;

                case 'size':
                    foreach (['width' => __('Breite', 'novemberkind-produkte'), 'height' => __('Höhe', 'novemberkind-produkte')] as $key => $label) {
                        $number = Input::number($value($key));
                        if ($number === null) {
                            /* translators: %s: Breite oder Höhe */
                            $errors[$key] = sprintf(__('Bitte gib die %s in cm ein, z. B. 7,5.', 'novemberkind-produkte'), $label);
                        }
                        $context[$key] = (string) $number;
                    }
                    break;

                case 'bookmark_width':
                    $context['width'] = $value('width');
                    if (!in_array($context['width'], ['5', '7'], true)) {
                        $errors['width'] = __('Bitte wähle die Breite.', 'novemberkind-produkte');
                    }
                    break;

                case 'a4':
                    $context['a4'] = $value('a4') === '1' ? '1' : '';
                    break;

                case 'technique':
                    $context['technique'] = $value('technique');
                    if (!in_array($context['technique'], self::TECHNIQUES, true)) {
                        $errors['technique'] = __('Bitte wähle die Technik.', 'novemberkind-produkte');
                    }
                    break;

                case 'year':
                    $context['year'] = $value('year');
                    if (!preg_match('/^(19|20)\d\d$/', $context['year']) || (int) $context['year'] > (int) Time::format('Y')) {
                        $errors['year'] = __('Bitte gib das Jahr vierstellig ein, z. B. 2026.', 'novemberkind-produkte');
                    }
                    break;

                case 'text':
                    $context['text'] = Input::textarea($input, 'text');
                    if ($context['text'] === '') {
                        $errors['text'] = __('Bitte beschreibe das Bild mit ein paar Sätzen.', 'novemberkind-produkte');
                    }
                    break;
            }
        }

        return [$context, $errors];
    }

    /**
     * Liest den Kontext eines bestehenden Produkts zurück, damit das Formular ihn anzeigen kann.
     *
     * @return array<string, string>
     */
    public function context_from_product(\WC_Product $product): array
    {
        $stored = $product->get_meta(self::META_CONTEXT);
        if (is_array($stored) && isset($stored['motif'])) {
            return array_map('strval', $stored);
        }

        $context = ['motif' => $this->motif_from_name($product->get_name())];
        $tags    = array_map('mb_strtolower', wp_list_pluck(wc_get_object_terms($product->get_id(), 'product_tag'), 'name'));

        foreach ($this->fields() as $field) {
            switch ($field) {
                case 'format':
                    $context['format'] = (float) $product->get_height() > (float) $product->get_width() ? 'hoch' : 'quer';
                    break;
                case 'finish':
                    $context['finish'] = in_array('glänzend', $tags, true) ? 'glaenzend' : (in_array('matt', $tags, true) ? 'matt' : '');
                    break;
                case 'size':
                    $context['width']  = self::from_shop_unit($product->get_width());
                    $context['height'] = self::from_shop_unit($product->get_height());
                    break;
                case 'bookmark_width':
                    $context['width'] = self::from_shop_unit($product->get_width());
                    break;
                case 'a4':
                    $context['a4'] = CardSizes::a4_enabled($product) ? '1' : '';
                    break;
                default:
                    $context[$field] = '';
            }
        }

        return $context;
    }

    /**
     * Beschreibungstext aus der Vorlage mit den Eingaben des Formulars.
     *
     * @param array<string, string> $context
     */
    public function description(array $context): string
    {
        $dimensions = $this->dimensions($context);
        $footer     = self::read_template('_footer');
        $template   = self::read_template($this->key);
        $finish     = $context['finish'] ?? '';

        $replacements = [
            '{nachhaltigkeit}'   => $this->config['plastic_free_note']
                ? ' Nachhaltigkeit liegt mir sehr am Herzen, deshalb werden alle Produkte bei mir so gut es geht plastikfrei versendet.'
                : '',
            '{motiv}'            => esc_html($context['motif']),
            '{breite}'           => self::format_number($dimensions['width'] ?? ''),
            '{hoehe}'            => self::format_number($dimensions['height'] ?? ''),
            '{oberflaeche_satz}' => $finish === 'glaenzend' ? 'Glänzender' : 'Matter',
            '{material}'         => $finish === 'glaenzend' ? 'Vinyl irisierend (glänzend), wasserabweisend' : 'Vinyl, weiß, matt, wasserabweisend',
            '{technik}'          => esc_html($context['technique'] ?? ''),
            '{masse}'            => $this->size_lines($context, $dimensions),
            '{karte}'            => ($context['a4'] ?? '') === '1' ? 'A6-Karte' : 'Karte',
            '{jahr}'             => esc_html($context['year'] ?? ''),
            '{beschreibung}'     => wpautop(esc_html($context['text'] ?? '')),
        ];

        return trim(strtr(strtr($template, ['{footer}' => $footer]), $replacements));
    }

    /**
     * Beschreibungstext aus includes/descriptions/. Fehlt die Datei, etwa bei einer Produktart aus dem Filter
     * `novemberkind_produkte_types`, bleibt der Text leer.
     */
    private static function read_template(string $name): string
    {
        $file = __DIR__ . "/descriptions/{$name}.html";

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- lokale Datei des Plugins
        return is_readable($file) ? (string) file_get_contents($file) : '';
    }

    /**
     * Ob die Beschreibung von Hand angepasst wurde: im Formular gespeichert oder, bei älteren
     * Produkten, abweichend vom Text, den die Vorlage heute erzeugen würde.
     */
    public function has_custom_description(\WC_Product $product): bool
    {
        if ($product->get_meta(self::META_CUSTOM_DESCRIPTION) === 'yes') {
            return true;
        }
        // Beide Seiten durch wp_kses_post, weil neuere WordPress-Versionen dabei die Attribute umsortieren
        $normalize = static fn(string $html): string => (string) preg_replace('/\s+/', ' ', trim(wp_kses_post($html)));

        return $normalize($product->get_description()) !== $normalize($this->description($this->context_from_product($product)));
    }

    /**
     * Maße für den Beschreibungstext, bei Karten mit A4 für beide Größen.
     *
     * @param array<string, string> $context
     * @param array{length?: string, width?: string, height?: string} $dimensions
     */
    private function size_lines(array $context, array $dimensions): string
    {
        if (($context['a4'] ?? '') !== '1') {
            return sprintf("• Breite: %s cm<br>\n• Höhe: %s cm", self::format_number($dimensions['width'] ?? ''), self::format_number($dimensions['height'] ?? ''));
        }

        $lines = [];
        foreach ([CardSizes::A6, CardSizes::A4] as $size) {
            [$width, $height] = CardSizes::dimensions($size, $context['format'] ?? 'quer');
            $lines[]          = sprintf('• Größe %s: %s × %s cm', $size, self::format_number($width), self::format_number($height));
        }

        return implode("<br>\n", $lines);
    }

    /**
     * Maße in cm aus der Vorlage, ersetzt durch Format oder eingegebene Maße.
     *
     * @param array<string, string> $context
     * @return array{length?: string, width?: string, height?: string}
     */
    public function dimensions(array $context): array
    {
        $dimensions = $this->config['dimensions'];

        if (isset($context['format'])) {
            [$dimensions['width'], $dimensions['height']] = $context['format'] === 'hoch' ? ['10.5', '15'] : ['15', '10.5'];
        }
        if (isset($context['width']) && $context['width'] !== '') {
            $dimensions['width'] = $context['width'];
        }
        if (isset($context['height']) && $context['height'] !== '') {
            $dimensions['height'] = $context['height'];
        }

        return $dimensions;
    }

    /**
     * Feste Schlagwörter der Produktart plus die aus Oberfläche oder Technik.
     *
     * @param array<string, string> $context
     * @return string[]
     */
    public function tags(array $context): array
    {
        $tags = $this->config['tags'];
        if (!empty($context['finish'])) {
            $tags[] = $context['finish'] === 'glaenzend' ? 'glänzend' : 'matt';
        }
        if (!empty($context['technique'])) {
            $tags[] = $context['technique'];
        }

        return $tags;
    }

    /**
     * Maß in cm → Wert in der Maßeinheit des Shops (WooCommerce-Einstellung).
     */
    public static function to_shop_unit(string $cm): string
    {
        return $cm === '' ? '' : wc_format_decimal(wc_get_dimension((float) $cm, (string) get_option('woocommerce_dimension_unit'), 'cm'), self::SHOP_UNIT_DECIMALS, true);
    }

    /**
     * Maß in der Maßeinheit des Shops → Wert in cm.
     */
    public static function from_shop_unit(string $value): string
    {
        return $value === '' ? '' : wc_format_decimal(wc_get_dimension((float) $value, 'cm'), self::FORM_DECIMALS, true);
    }

    /**
     * Zahl für die Anzeige mit Komma, z. B. „10,5“.
     */
    public static function format_number(string $value): string
    {
        return $value === '' ? '' : str_replace('.', ',', (string) (float) $value);
    }
}
