<?php

declare(strict_types=1);

namespace NovemberkindProdukte;

defined('ABSPATH') || exit;

/**
 * Legt Produkte nach der Vorlage ihrer Produktart an und ändert sie. Regeln siehe CLAUDE.md.
 *
 * @phpstan-type Values array{context: array<string, string>, with_a4: bool, sku: string, price: string, stock: ?int, status: string, publish_at: ?int, price_a4: ?string, stock_a4: ?int, sale: ?string, sale_a4: ?string, sale_from: ?int, sale_to: ?int, image_id: int, own_gallery: int[], description: string, custom: bool, tags: string[]}
 */
final class ProductService
{
    public const STATUSES = ['draft', 'publish', 'future'];
    // Alle Produkte, die in der Verwaltung erscheinen, also ohne Papierkorb
    public const LISTED_STATUSES = ['publish', 'future', 'draft', 'pending', 'private'];

    // Fehlerdaten mit dem aktuellen Bestand je Feld, wenn er sich seit dem Öffnen des Formulars geändert hat
    public const STOCK_CONFLICT = 'stock_conflict';

    // Artikelnummern wie A000123: Muster mit der Zahl als Gruppe und Format für die nächste freie Nummer
    public const SKU_PATTERN = '/^A(\d{6})$/';
    public const SKU_FORMAT = 'A%06d';
    // Gewicht auf Gramm genau
    private const WEIGHT_DECIMALS = 3;

    // Seitenlayout des Themes Divi wie bei allen bestehenden Produkten: ohne Seitenleiste
    private const DIVI_LAYOUT = '_et_pb_page_layout';
    private const DIVI_DEFAULTS = [
        '_et_pb_page_layout'  => 'et_no_sidebar',
        '_et_pb_side_nav'     => 'off',
        '_et_pb_post_hide_nav' => 'default',
    ];

    /**
     * Prüft die Eingaben, sichert den bisherigen Stand und schreibt das Produkt.
     *
     * @param array<string, mixed> $data Rohdaten aus dem Formular
     * @return \WC_Product|\WP_Error Produkt oder Fehler mit Meldungen je Feld in `get_error_data()`
     */
    public function save(ProductType $type, array $data, int $product_id = 0): \WC_Product|\WP_Error
    {
        $existing = null;
        if ($product_id !== 0) {
            $existing = self::find($product_id);
            if ($existing === null) {
                return new \WP_Error('not_found', __('Dieses Produkt gibt es nicht mehr.', 'novemberkind-produkte'));
            }
            if (ProductType::detect($existing)?->key() !== $type->key()) {
                return new \WP_Error('wrong_type', __('Dieses Produkt passt nicht zur gewählten Produktart.', 'novemberkind-produkte'));
            }
        }

        $values = $this->validate($type, $data, $existing);
        if (is_wp_error($values)) {
            return $values;
        }

        if ($existing === null) {
            $product = $type->is_variable() || $values['with_a4'] ? new \WC_Product_Variable() : new \WC_Product_Simple();
        } else {
            // Stand vor der Änderung sichern; ohne Sicherung wird nichts geändert
            $backup = (new Backups())->create($existing);
            if (is_wp_error($backup)) {
                return $backup;
            }
            $converts = $values['with_a4'] && !$existing instanceof \WC_Product_Variable;
            if ($converts && $values['sale'] === null) {
                // Ein gesperrtes Angebot aus WooCommerce geht mit seinem Zeitraum auf die A6-Variante über
                $values['sale']      = (string) $existing->get_sale_price('edit');
                $values['sale_from'] = $existing->get_date_on_sale_from('edit')?->getTimestamp();
                $values['sale_to']   = $existing->get_date_on_sale_to('edit')?->getTimestamp();
            }
            // Einfache Karte bekommt A4: WooCommerce wandelt den Typ beim Speichern um, Fotos und Artikelnummer bleiben
            $product = $converts ? new \WC_Product_Variable($existing->get_id()) : $existing;
        }

        return $this->write($type, $product, $values, $existing === null);
    }

    /**
     * Produkt, das in der Verwaltung erscheint, also nicht im Papierkorb, sonst null.
     */
    public static function find(int $id): ?\WC_Product
    {
        $product = $id > 0 ? wc_get_product($id) : null;

        return $product instanceof \WC_Product && in_array($product->get_status('edit'), self::LISTED_STATUSES, true) ? $product : null;
    }

    /**
     * Prüft alle Eingaben, ohne etwas zu ändern.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|\WP_Error
     * @phpstan-return Values|\WP_Error
     */
    private function validate(ProductType $type, array $data, ?\WC_Product $existing): array|\WP_Error
    {
        [$context, $errors] = $type->parse($data);
        // Karten mit A4 sind Variantenprodukte mit den Größen A6 und A4
        $with_a4 = $type->has_field('a4') && ($context['a4'] ?? '') === '1';

        $sku = strtoupper(Input::text($data, 'sku'));
        if (!preg_match(self::SKU_PATTERN, $sku)) {
            $errors['sku'] = __('Bitte gib die Artikelnummer im Format A000123 ein.', 'novemberkind-produkte');
        } else {
            $owner = wc_get_product_id_by_sku($sku);
            if ($owner && $owner !== $existing?->get_id()) {
                /* translators: 1: Artikelnummer, 2: Produktname */
                $errors['sku'] = sprintf(__('Die Artikelnummer %1$s gehört schon zu „%2$s“.', 'novemberkind-produkte'), $sku, get_the_title($owner));
            } else {
                $conflict = self::variation_sku_conflict($type, $existing, $sku, $with_a4);
                if ($conflict !== null) {
                    $errors['sku'] = $conflict;
                }
            }
        }

        $price = Input::price(Input::value($data, 'price'));
        if ($price === null) {
            $errors['price'] = __('Bitte gib einen Preis ein, z. B. 24,90.', 'novemberkind-produkte');
        }
        $stock_state = $existing ? self::stock_state($existing) : null;
        $conflicts   = [];
        $stock       = $type->is_unique() ? null : self::parse_stock($data, 'stock', $stock_state, $errors, $conflicts);

        $status     = Input::status($data, self::STATUSES, $existing instanceof \WC_Product ? $existing->get_status() : '');
        $publish_at = null;
        if ($status === 'future') {
            $publish_at = Input::datetime($data, 'publish');
            if ($publish_at === null) {
                $errors['publish'] = __('Bitte wähle das Datum für die Veröffentlichung.', 'novemberkind-produkte');
            } elseif ($publish_at <= time()) {
                $errors['publish'] = __('Der Zeitpunkt liegt in der Vergangenheit. Wähle einen späteren oder stelle das Produkt direkt online.', 'novemberkind-produkte');
            }
        }

        $price_a4 = null;
        $stock_a4 = null;
        if ($with_a4) {
            $price_a4 = Input::price(Input::value($data, 'price_a4'));
            if ($price_a4 === null) {
                $errors['price_a4'] = __('Bitte gib einen Preis für A4 ein, z. B. 5,00.', 'novemberkind-produkte');
            }
            $stock_a4 = self::parse_stock($data, 'stock_a4', $stock_state, $errors, $conflicts);
        }

        // null heißt: Feld nicht gesendet, der bisherige Angebotspreis bleibt (z. B. mit Zeitraum aus WooCommerce)
        $sale    = self::parse_sale($data, 'sale', $price, $errors);
        $sale_a4 = $with_a4 ? self::parse_sale($data, 'sale_a4', $price_a4, $errors) : null;

        if ($errors !== [] || $price === null) {
            $error = Input::invalid($errors);
            if ($conflicts !== []) {
                $error->add_data($conflicts, self::STOCK_CONFLICT);
            }

            return $error;
        }

        $image_id    = Input::id($data, 'image_id');
        $image_id    = self::usable_image($image_id, $existing) ? $image_id : 0;
        $own_gallery = array_values(array_filter(
            array_diff(Input::ids($data, 'gallery_ids'), [$image_id]),
            static fn(int $id): bool => self::usable_image($id, $existing) && !$type->is_back_image($id)
        ));
        $description = Input::html($data, 'description');

        return [
            'context'     => $context,
            'with_a4'     => $with_a4,
            'sku'         => $sku,
            'price'       => $price,
            'stock'       => $stock,
            'status'      => $status,
            'publish_at'  => $publish_at,
            'price_a4'    => $price_a4,
            'stock_a4'    => $stock_a4,
            'sale'        => $sale,
            'sale_a4'     => $sale_a4,
            'sale_from'   => null,
            'sale_to'     => null,
            'image_id'    => $image_id,
            'own_gallery' => $own_gallery,
            'description' => $description,
            // Eine leere eigene Beschreibung gilt nicht, dann kommt der Text aus der Vorlage
            'custom'      => Input::value($data, 'description_custom') === '1' && trim(wp_strip_all_tags($description)) !== '',
            'tags'        => Input::tags(Input::value($data, 'tags')),
        ];
    }

    /**
     * Schreibt geprüfte Werte in ein neues oder bestehendes Produkt, dazu Fotos, Germanized-Felder und Varianten.
     *
     * @param array<string, mixed> $values
     * @phpstan-param Values $values
     */
    private function write(ProductType $type, \WC_Product $product, array $values, bool $is_new): \WC_Product|\WP_Error
    {
        $context = $values['context'];
        $sized   = $type->has_field('a4') && $product instanceof \WC_Product_Variable;
        $context_changed = $is_new || $context != $type->context_from_product($product);

        $product->set_name($type->product_name($context['motif']));
        $product->set_short_description($type->short_description($context['motif']));
        $product->set_description($values['custom'] ? $values['description'] : $type->description($context));
        $values['custom'] ? $product->update_meta_data(ProductType::META_CUSTOM_DESCRIPTION, 'yes') : $product->delete_meta_data(ProductType::META_CUSTOM_DESCRIPTION);

        if ($context_changed) {
            $dimensions = $type->dimensions($context);
            $product->set_length(ProductType::to_shop_unit($dimensions['length'] ?? ''));
            $product->set_width(ProductType::to_shop_unit($dimensions['width'] ?? ''));
            $product->set_height(ProductType::to_shop_unit($dimensions['height'] ?? ''));
        }

        // Kategorien aus anderen Zusammenhängen bleiben beim Ändern erhalten
        $product->set_category_ids(array_values(array_unique([
            ...($is_new ? [] : $product->get_category_ids()),
            ...ShopData::category_ids($type->config('category')),
        ])));
        $product->set_tag_ids($this->tag_ids([...$type->tags($context), ...$values['tags']]));
        $product->set_image_id($values['image_id'] ?: '');
        // Buttons zeigen nach den eigenen Fotos die Rückseiten, beim Ändern die, die das Produkt schon hat
        $product->set_gallery_image_ids([
            ...$values['own_gallery'],
            ...($type->is_variable() ? ($is_new ? $type->back_image_ids() : $type->back_images_of($product)) : []),
        ]);
        $product->set_status($values['status']);
        if ($values['publish_at'] !== null) {
            // WordPress veröffentlicht zum Beitragsdatum, WooCommerce führt es als Erstelldatum
            $product->set_date_created($values['publish_at']);
        } elseif (!$is_new && $product->get_date_created('edit')?->getTimestamp() > time()) {
            // Ein Datum in der Zukunft würde WordPress beim Veröffentlichen erneut planen, deshalb zurück auf jetzt
            $product->set_date_created(time());
        }
        foreach (self::DIVI_DEFAULTS as $key => $value) {
            // Das Layout immer setzen, die übrigen Felder nur ergänzen
            if ($key === self::DIVI_LAYOUT || $product->get_meta($key) === '') {
                $product->update_meta_data($key, $value);
            }
        }
        $product->update_meta_data(ProductType::META_TYPE, $type->key());
        // Ein neues Metafeld legt WooCommerce über add_metadata an, das Backslashes auch aus Arrays entfernt; Ändern nicht
        $product->update_meta_data(ProductType::META_CONTEXT, $product->meta_exists(ProductType::META_CONTEXT) ? $context : wp_slash($context));

        $sku_changed = $product->get_sku('edit') !== $values['sku'];
        $product->set_sku($values['sku']);

        if ($is_new) {
            $product->set_shipping_class_id(ShopData::shipping_class_id($type->config('shipping_class')));
            $weight = (string) $type->config('weight');
            $product->set_weight($weight === '' ? '' : wc_format_decimal(wc_get_weight((float) $weight, (string) get_option('woocommerce_weight_unit'), 'kg'), self::WEIGHT_DECIMALS, true));
            $product->set_reviews_allowed(true);
            $product->set_backorders('no');
            if ($type->is_unique()) {
                $product->set_manage_stock(true);
                $product->set_stock_quantity(1);
                $product->set_sold_individually(true);
            }
        }

        if (!$type->is_unique() && !$sized) {
            $product->set_manage_stock($values['stock'] !== null);
            $product->set_stock_quantity($values['stock']);
            if ($values['stock'] === null) {
                $product->set_stock_status('instock');
            }
        }

        if (!$product instanceof \WC_Product_Variable) {
            $product->set_regular_price($values['price']);
            if ($values['sale'] !== null) {
                $product->set_sale_price($values['sale']);
            }
        }

        $product->save();
        $this->name_images($product, [$values['image_id'], ...$values['own_gallery']]);
        $this->save_germanized($product, $type, $context['motif'], $is_new);

        if ($type->is_variable()) {
            $is_new ? $this->create_variations($product, $type, $values['price'], $values['sale']) : $this->update_variations($product, $values['price'], $values['sale'], $sku_changed);
            \WC_Product_Variable::sync($product->get_id());
        }
        if ($sized && $product instanceof \WC_Product_Variable) {
            (new CardSizes())->apply($product, $context['format'] ?? 'quer', $values['with_a4'], [
                'price'    => $values['price'],
                'stock'    => $values['stock'],
                'price_a4' => $values['price_a4'],
                'stock_a4' => $values['stock_a4'],
                'sale'     => $values['sale'],
                'sale_a4'  => $values['sale_a4'],
                'sale_from' => $values['sale_from'],
                'sale_to'   => $values['sale_to'],
            ], $sku_changed);
        }

        return wc_get_product($product->get_id()) ?: new \WP_Error('save', __('Das Produkt konnte nicht gespeichert werden.', 'novemberkind-produkte'));
    }

    /**
     * Bestand für das Formular, leer heißt nicht gezählt. `stock_a4` nur bei Karten in A4.
     *
     * @return array{stock: string, stock_a4: string}
     */
    public static function stock_state(\WC_Product $product): array
    {
        $values = CardSizes::values($product, '');

        return ['stock' => $values['stock'], 'stock_a4' => $values['stock_a4']];
    }

    /**
     * Lagerbestand aus dem Formular: leer heißt, der Bestand wird nicht gezählt. `<Feld>_original` ist der Stand beim
     * Öffnen des Formulars: Ein unverändertes Feld behält den aktuellen Bestand, damit Verkäufe zählen. Haben sich
     * Feld und Bestand geändert, ist das ein Fehler.
     *
     * @param array<string, mixed>       $data
     * @param array<string, string>|null $current   Bestand je Feld, null bei neuen Produkten
     * @param array<string, string>      $errors
     * @param array<string, string>      $conflicts aktueller Bestand der Felder mit Konflikt
     */
    private static function parse_stock(array $data, string $field, ?array $current, array &$errors, array &$conflicts): ?int
    {
        $raw = trim(Input::value($data, $field));
        if ($current !== null && array_key_exists("{$field}_original", $data)) {
            $original = trim(Input::value($data, "{$field}_original"));
            $now      = $current[$field];
            if ($raw === $original) {
                return $now === '' ? null : (int) $now;
            }
            if ($now !== $original && $raw !== $now) {
                $label = static fn(string $stock): string => $stock === '' ? __('nicht gezählt', 'novemberkind-produkte') : $stock;
                /* translators: 1: Bestand beim Öffnen, 2: aktueller Bestand */
                $errors[$field]    = sprintf(__('Der Lagerbestand hat sich inzwischen geändert, z. B. durch einen Verkauf (vorher: %1$s, jetzt: %2$s). Bitte prüfe deine Eingabe und speichere noch einmal.', 'novemberkind-produkte'), $label($original), $label($now));
                $conflicts[$field] = $now;

                return null;
            }
        }
        if ($raw !== '' && !ctype_digit($raw)) {
            $errors[$field] = __('Der Lagerbestand muss eine ganze Zahl ab 0 sein.', 'novemberkind-produkte');
        }

        return $raw === '' || !ctype_digit($raw) ? null : (int) $raw;
    }

    /**
     * Meldung, wenn eine Artikelnummer der Varianten (A000123-1, -2, …) schon zu einem anderen Produkt gehört.
     * WooCommerce bräche sonst beim Speichern der Variante ab, nachdem das Hauptprodukt schon geändert ist.
     */
    private static function variation_sku_conflict(ProductType $type, ?\WC_Product $product, string $sku, bool $with_a4): ?string
    {
        $count = match (true) {
            $type->is_variable() => count($type->config('variations')['options'] ?? []),
            $type->has_field('a4') && ($with_a4 || ($product && CardSizes::has_sizes($product))) => count(CardSizes::POSITIONS),
            default => 0,
        };
        $own = $product ? array_map('intval', $product->get_children()) : [];
        for ($position = 1; $position <= $count; $position++) {
            $variation_sku = "{$sku}-{$position}";
            $owner         = wc_get_product_id_by_sku($variation_sku);
            if ($owner && !in_array($owner, $own, true)) {
                return sprintf(
                    /* translators: 1: Artikelnummer einer Variante, 2: Produktname */
                    __('Die Artikelnummer %1$s für eine Variante gehört schon zu „%2$s“. Bitte wähle eine andere Artikelnummer.', 'novemberkind-produkte'),
                    $variation_sku,
                    get_the_title(wp_get_post_parent_id($owner) ?: $owner)
                );
            }
        }

        return null;
    }

    /**
     * Angebotspreis aus dem Formular: '' für keinen, null wenn das Feld fehlt (gesperrt), sonst der Preis.
     *
     * @param array<string, mixed>  $data
     * @param array<string, string> $errors
     */
    private static function parse_sale(array $data, string $field, ?string $regular, array &$errors): ?string
    {
        if (!array_key_exists($field, $data)) {
            return null;
        }
        $raw = trim(Input::value($data, $field));
        if ($raw === '') {
            return '';
        }
        $sale = Input::price($raw);
        if ($sale === null || (float) $sale <= 0) {
            $errors[$field] = __('Bitte gib den Angebotspreis wie einen Preis ein, z. B. 1,99, oder lass das Feld leer.', 'novemberkind-produkte');
        } elseif ($regular !== null && (float) $sale >= (float) $regular) {
            $errors[$field] = __('Der Angebotspreis muss niedriger sein als der normale Preis.', 'novemberkind-produkte');
        }

        return $sale;
    }

    /**
     * Angebotspreise für das Formular. Gesperrt, wenn ein Angebot einen Zeitraum hat oder je Variante verschieden ist;
     * das bleibt in der WooCommerce-Maske, damit das Formular nichts davon überschreibt.
     *
     * @return array{sale: string, sale_a4: string, sale_locked: bool}
     */
    public static function sale_state(\WC_Product $product): array
    {
        $items = $product instanceof \WC_Product_Variable
            ? array_filter(array_map('wc_get_product', $product->get_children()))
            : [$product];
        $a4    = CardSizes::has_sizes($product) ? CardSizes::variation($product, CardSizes::A4) : null;
        $main  = array_filter($items, static fn(\WC_Product $item): bool => $a4 === null || $item->get_id() !== $a4->get_id());

        $dated  = array_filter($items, static fn(\WC_Product $item): bool => $item->get_date_on_sale_from('edit') !== null || $item->get_date_on_sale_to('edit') !== null);
        $prices = array_unique(array_map(static fn(\WC_Product $item): string => (string) $item->get_sale_price('edit'), $main));

        return [
            'sale'        => count($prices) === 1 ? (string) reset($prices) : '',
            'sale_a4'     => $a4 ? (string) $a4->get_sale_price('edit') : '',
            'sale_locked' => $dated !== [] || count($prices) > 1,
        ];
    }

    /**
     * Schlagwörter eines Produkts ohne die, die aus der Vorlage kommen.
     *
     * @return string[]
     */
    public static function motif_tags(\WC_Product $product, ProductType $type): array
    {
        $fixed = array_map('mb_strtolower', $type->tags($type->context_from_product($product)));

        return array_values(array_filter(
            wp_list_pluck(wc_get_object_terms($product->get_id(), 'product_tag'), 'name'),
            static fn(string $tag): bool => !in_array(mb_strtolower($tag), $fixed, true)
        ));
    }

    /**
     * @param string[] $names
     * @return int[]
     */
    private function tag_ids(array $names): array
    {
        $ids = [];
        foreach ($names as $name) {
            $term = get_term_by('name', $name, 'product_tag');
            if (!$term instanceof \WP_Term) {
                $created = wp_insert_term($name, 'product_tag');
                $term    = is_wp_error($created) ? null : get_term($created['term_id'], 'product_tag');
            }
            if ($term instanceof \WP_Term) {
                $ids[] = $term->term_id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Benennt neue Fotos nach der Artikelnummer: „A000009-1024.webp“, bei mehreren „A000009-1-1024.webp“ usw.
     *
     * @param int[] $image_ids eigene Fotos des Produkts in Anzeigereihenfolge
     */
    private function name_images(\WC_Product $product, array $image_ids): void
    {
        $sku = $product->get_sku();
        $ids = array_values(array_unique(array_filter($image_ids)));
        if ($sku === '' || $ids === []) {
            return;
        }

        $highest = 0;
        $new     = [];
        foreach ($ids as $id) {
            $name = wp_basename((string) get_attached_file($id));
            if (!str_starts_with($name, $sku . '-')) {
                // Nur eigene Uploads umbenennen, damit Links auf andere Medien gültig bleiben
                if (ImageProcessor::is_own_upload($id)) {
                    $new[] = $id;
                }
            } else {
                $highest = max($highest, preg_match('/^' . preg_quote($sku, '/') . '-(\d{1,2})-/', $name, $match) ? (int) $match[1] : 1);
            }
        }

        $processor = new ImageProcessor();
        foreach ($new as $id) {
            $base = count($ids) === 1 ? $sku : $sku . '-' . ++$highest;
            $processor->rename($id, $base);
            wp_update_post([
                'ID'          => $id,
                'post_parent' => $product->get_id(),
                'post_title'  => pathinfo((string) get_attached_file($id), PATHINFO_FILENAME),
            ]);
            if (get_post_meta($id, '_wp_attachment_image_alt', true) === '') {
                update_post_meta($id, '_wp_attachment_image_alt', wp_slash($product->get_name()));
            }
        }
    }

    private function save_germanized(\WC_Product $product, ProductType $type, string $motif, bool $is_new): void
    {
        if (!function_exists('wc_gzd_get_product')) {
            return;
        }

        $gzd = wc_gzd_get_product($product);
        $gzd->set_mini_desc($type->cart_description($motif));
        if ($is_new) {
            $slug = ShopData::delivery_time_slug($type->config('delivery_time'));
            if ($slug !== '') {
                $gzd->set_default_delivery_time_slug($slug);
            }
        }
        // Germanized speichert das Produkt nur mit, wenn sich die Lieferzeit ändert
        $gzd->save();
        $product->save();
    }

    private function create_variations(\WC_Product $product, ProductType $type, string $price, ?string $sale): void
    {
        $config    = $type->config('variations');
        $attribute = new \WC_Product_Attribute();
        $attribute->set_name($config['attribute']);
        $attribute->set_options(array_column($config['options'], 'name'));
        $attribute->set_visible(true);
        $attribute->set_variation(true);

        $key = sanitize_title($config['attribute']);
        $product->set_attributes([$attribute]);
        $product->set_default_attributes([$key => $config['default']]);
        $product->save();

        foreach ($config['options'] as $position => $option) {
            $variation = new \WC_Product_Variation();
            $variation->set_parent_id($product->get_id());
            $variation->set_attributes([$key => $option['name']]);
            $variation->set_regular_price($price);
            $variation->set_sale_price((string) $sale);
            $variation->set_sku($product->get_sku() . '-' . ($position + 1));
            $variation->set_menu_order($position + 1);
            $variation->set_tax_class('parent');
            $variation->save();

            if (!empty($option['safety_instructions']) && function_exists('wc_gzd_get_product')) {
                wc_gzd_get_product($variation)->set_safety_instructions($option['safety_instructions']);
                $variation->save();
            }
        }
    }

    /**
     * Preis und Angebotspreis für alle Varianten; bei neuer Artikelnummer auch deren Nummern (A000123-1, -2, …).
     */
    private function update_variations(\WC_Product $product, string $price, ?string $sale, bool $sku_changed): void
    {
        foreach ($product->get_children() as $position => $child_id) {
            $variation = wc_get_product($child_id);
            if (!$variation) {
                continue;
            }
            $variation->set_regular_price($price);
            if ($sale !== null) {
                $variation->set_sale_price($sale);
            }
            if ($sku_changed) {
                $variation->set_sku($product->get_sku() . '-' . ($position + 1));
            }
            $variation->save();
        }
    }

    /**
     * Fotos, die ein Produkt verwenden darf: über das Plugin hochgeladen oder schon am Produkt.
     * Andere Medien wie Logo oder Blogbilder bleiben so unberührt.
     */
    public static function usable_image(int $id, ?\WC_Product $product): bool
    {
        if (!$id || !wp_attachment_is_image($id) || !current_user_can('edit_post', $id)) {
            return false;
        }

        return ImageProcessor::is_own_upload($id)
            || ($product && in_array($id, [(int) $product->get_image_id(), ...array_map('intval', $product->get_gallery_image_ids())], true));
    }
}
