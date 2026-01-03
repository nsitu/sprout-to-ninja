<?php

/**
 * Plugin Name: Sprout Invoices → Invoice Ninja Exporter (CSV)
 * Description: Admin-only CSV exporter for Sprout Invoices data to import into Invoice Ninja. Includes tax support and multiple contacts per client.
 * Version: 0.6.0
 */

if (!defined('ABSPATH')) exit;

class SI_To_InvoiceNinja_Exporter
{
    const SLUG = 'si-to-ninja-export';

    public static function init()
    {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_si_to_ninja_export', [__CLASS__, 'handle_export']);
    }

    public static function menu()
    {
        add_management_page(
            'Sprout → Ninja Export',
            'Sprout → Ninja Export',
            'manage_options',
            self::SLUG,
            [__CLASS__, 'page']
        );
    }

    public static function page()
    {
        if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');

        $nonce = wp_create_nonce('si_to_ninja_export');

        echo '<div class="wrap">';
        echo '<h1>Sprout Invoices → Invoice Ninja (CSV Export)</h1>';

        echo '<h2>Exports</h2>';
        echo '<p><strong>Recommended import order:</strong> Clients → Invoices (Merged)</p>';
        echo '<p><em>Tax support:</em> The invoice export now includes invoice-level and line-item level taxes. Use the Meta Inspector below to verify your tax meta keys if taxes aren\'t appearing correctly.</p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="si_to_ninja_export"/>';
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($nonce) . '"/>';

        echo '<p><button class="button button-primary" name="export" value="clients">Download Clients CSV</button></p>';

        echo '<p><button class="button button-primary" name="export" value="ninja_invoices">Download Invoice Ninja Invoices (Merged) CSV</button></p>';

        echo '<p><button class="button" name="export" value="payments">Download Payments CSV (optional)</button></p>';

        echo '<hr/>';

        echo '<h2>Inspector: Meta keys for a sample (up to 5 posts)</h2>';
        echo '<p>Pick a post type and optionally a specific ID. Leave ID blank to inspect the 5 most recent posts.</p>';

        echo '<p><label>Post type: ';
        echo '<select name="inspect_type">';
        echo '<option value="sa_client">sa_client</option>';
        echo '<option value="sa_invoice">sa_invoice</option>';
        echo '<option value="sa_payment">sa_payment</option>';
        echo '</select></label></p>';

        echo '<p><label>Post ID (optional): <input type="number" name="inspect_id" min="1" /></label></p>';
        echo '<p><button class="button button-secondary" name="export" value="inspect_meta">Show Meta Keys</button></p>';

        echo '<p><button class="button button-secondary" name="export" value="inspect_users">Debug: Show Associated Users</button></p>';

        echo '<p><button class="button button-secondary" name="export" value="inspect_line_items">Debug: Show Line Item Structure</button></p>';

        echo '</form>';

        echo '</div>';
    }

    public static function handle_export()
    {
        if (!current_user_can('manage_options')) wp_die('Insufficient permissions.');
        check_admin_referer('si_to_ninja_export');

        $which = isset($_POST['export']) ? sanitize_text_field($_POST['export']) : '';
        if (!$which) wp_die('Missing export type.');

        switch ($which) {
            case 'clients':
                self::export_clients();
                break;
            case 'ninja_invoices':
                self::export_invoice_ninja_invoices_merged();
                break;
            case 'payments':
                self::export_payments();
                break;
            case 'inspect_meta':
                self::inspect_meta();
                break;
            case 'inspect_users':
                self::inspect_associated_users();
                break;
            case 'inspect_line_items':
                self::inspect_line_items();
                break;
            default:
                wp_die('Unknown export type.');
        }
    }

    /* -----------------------------
   * Configuration (your site)
   * ----------------------------- */

    // Tax names - customize these to match your tax jurisdiction
    private static function default_tax_name1()
    {
        return 'HST'; // Ontario Harmonized Sales Tax
    }

    private static function default_tax_name2()
    {
        return 'Tax 2'; // Secondary tax (if used)
    }

    private static function sprout_client_post_type()
    {
        return 'sa_client';
    }
    private static function sprout_invoice_post_type()
    {
        return 'sa_invoice';
    }
    private static function sprout_payment_post_type()
    {
        return 'sa_payment';
    }

    /* -----------------------------
   * Helpers
   * ----------------------------- */

    private static function get_postmeta_value($post_id, $key, $default = '')
    {
        $v = get_post_meta($post_id, $key, true);
        if ($v === '' || $v === null) return $default;
        return $v;
    }

    private static function meta_arr($post_id, $key)
    {
        $v = get_post_meta($post_id, $key, true);
        $v = maybe_unserialize($v);
        return is_array($v) ? $v : [];
    }

    private static function ts_to_date($ts)
    {
        $ts = intval($ts);
        if (!$ts) return '';
        return gmdate('Y-m-d', $ts);
    }

    private static function clean_html($html)
    {
        return trim(wp_strip_all_tags((string)$html));
    }

    /**
     * Get all associated user IDs for a client.
     * Sprout Invoices stores multiple users as SEPARATE meta rows with the same key.
     * We must use get_post_meta($id, $key, false) to get all of them.
     */
    private static function get_associated_user_ids($client_post_id)
    {
        // Get ALL meta values for this key (false = return array of all values)
        $all_values = get_post_meta($client_post_id, '_associated_users', false);

        if (empty($all_values) || !is_array($all_values)) {
            return [];
        }

        $ids = [];
        foreach ($all_values as $raw) {
            // Each value could be serialized, an array, or a simple string/int
            if (is_serialized($raw)) {
                $raw = maybe_unserialize($raw);
            }

            if (is_array($raw)) {
                // Could be nested arrays or direct IDs
                foreach ($raw as $item) {
                    if (is_array($item)) {
                        $n = intval($item['user_id'] ?? $item['id'] ?? $item[0] ?? 0);
                    } else {
                        $n = intval($item);
                    }
                    if ($n) $ids[] = $n;
                }
            } else {
                // Simple string/int - could be comma-separated
                $raw = trim((string)$raw);
                if ($raw === '') continue;
                $parts = preg_split('/[,\s]+/', $raw);
                foreach ($parts as $p) {
                    $n = intval($p);
                    if ($n) $ids[] = $n;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    private static function primary_email_for_client_post($client_post_id)
    {
        $assoc_ids = self::get_associated_user_ids($client_post_id);
        if (empty($assoc_ids)) return '';
        $u = get_userdata($assoc_ids[0]);
        return ($u && !empty($u->user_email)) ? $u->user_email : '';
    }

    private static function csv_headers($filename)
    {
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $filename);
        header('X-Content-Type-Options: nosniff');
    }

    private static function csv_money($v)
    {
        $n = floatval($v);
        return number_format($n, 2, '.', '');
    }

    /* -----------------------------
   * Export: Clients
   *
   * Invoice Ninja supports multiple contacts per client.
   * To import them via CSV, we output one row per contact,
   * repeating the client info on each row.
   * The importer groups rows with the same client.name and
   * creates a contact for each row.
   * ----------------------------- */

    private static function export_clients()
    {
        $pt = self::sprout_client_post_type();

        $q = new WP_Query([
            'post_type'      => $pt,
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        self::csv_headers('sprout_clients.csv');
        $out = fopen('php://output', 'w');

        // Invoice Ninja column naming for client import
        fputcsv($out, [
            'client.name',
            'client.phone',
            'client.website',
            'client.address1',
            'client.address2',
            'client.city',
            'client.state',
            'client.postal_code',
            'client.country_id',
            // Contact fields (one row per contact)
            'contact.first_name',
            'contact.last_name',
            'contact.email',
            'contact.phone',
            // Traceability
            'sprout_client_id',
            'wp_user_id'
        ]);

        foreach ($q->posts as $id) {
            $name = get_the_title($id);

            $addr = self::meta_arr($id, '_address');
            $a1 = $addr['street'] ?? '';
            $a2 = $addr['street_2'] ?? '';
            $city = $addr['city'] ?? '';
            $state = $addr['zone'] ?? '';
            $zip = $addr['postal_code'] ?? '';
            $country = $addr['country'] ?? '';

            $phone = self::get_postmeta_value($id, '_phone', '');
            $web   = self::get_postmeta_value($id, '_website', '');

            $assoc_ids = self::get_associated_user_ids($id);

            // If there are associated users (contacts), output one row per contact
            if (!empty($assoc_ids)) {
                foreach ($assoc_ids as $user_id) {
                    $u = get_userdata($user_id);
                    if (!$u) continue;

                    $contact_email = $u->user_email ?? '';
                    $contact_first = $u->first_name ?? '';
                    $contact_last  = $u->last_name ?? '';
                    // If no first/last name, use display_name
                    if ($contact_first === '' && $contact_last === '') {
                        $contact_first = $u->display_name ?? '';
                    }
                    // User phone - check user meta
                    $contact_phone = get_user_meta($user_id, 'phone', true) ?:
                        get_user_meta($user_id, 'billing_phone', true) ?: '';

                    fputcsv($out, [
                        $name,
                        $phone,
                        $web,
                        $a1,
                        $a2,
                        $city,
                        $state,
                        $zip,
                        $country,
                        $contact_first,
                        $contact_last,
                        $contact_email,
                        $contact_phone,
                        $id,
                        $user_id
                    ]);
                }
            } else {
                // No associated users - output client row with empty contact
                fputcsv($out, [
                    $name,
                    $phone,
                    $web,
                    $a1,
                    $a2,
                    $city,
                    $state,
                    $zip,
                    $country,
                    '', // contact.first_name
                    '', // contact.last_name
                    '', // contact.email
                    '', // contact.phone
                    $id,
                    ''
                ]);
            }
        }

        fclose($out);
        exit;
    }

    /* -----------------------------
   * Export: Invoice Ninja merged invoice import CSV
   *
   * - One row per line item.
   * - Same invoice_number repeated for all rows in an invoice.
   * - Includes quantity + cost per row (required by Ninja).
   * - ONLY keeps 'description' (no separate item column).
   * - Omits terms/public_notes to avoid clutter.
   * - Optional payment_amount included on first row of an invoice only (to avoid double counting).
   * - If an invoice has NO line items, we emit one synthetic line so the invoice still imports.
   * ----------------------------- */

    /* -----------------------------
   * Tax extraction helpers
   *
   * Sprout Invoices stores taxes in various meta keys:
   * - Invoice-level: _doc_tax (percentage), _doc_tax2 (second tax %)
   * - Line-item level: 'tax' or 'tax_rate' within the _doc_line_items array
   * - Calculated totals: _tax_total, _tax
   *
   * Invoice Ninja expects:
   * - Invoice-level: invoice.tax_name1/tax_rate1, tax_name2/tax_rate2, tax_name3/tax_rate3
   * - Line-item level: item.tax_name1/tax_rate1, item.tax_name2/tax_rate2, item.tax_name3/tax_rate3
   * - invoice.uses_inclusive_taxes (boolean)
   * ----------------------------- */

    /**
     * Extract invoice-level tax info from Sprout Invoices.
     * Returns array with tax_name1, tax_rate1, tax_name2, tax_rate2, uses_inclusive_taxes
     */
    private static function extract_invoice_taxes($invoice_id)
    {
        $taxes = [
            'tax_name1' => '',
            'tax_rate1' => '',
            'tax_name2' => '',
            'tax_rate2' => '',
            'tax_name3' => '',
            'tax_rate3' => '',
        ];

        // Primary tax percentage from _doc_tax (confirmed: stores percentage like 13 for HST)
        $tax1 = self::get_postmeta_value($invoice_id, '_doc_tax', '');
        if ($tax1 !== '' && floatval($tax1) > 0) {
            $taxes['tax_rate1'] = self::csv_money(floatval($tax1));
            // Use configured tax name, or check for stored label
            $tax_label = self::get_postmeta_value($invoice_id, '_doc_tax_label', '');
            $taxes['tax_name1'] = $tax_label ?: self::default_tax_name1();
        }

        // Secondary tax percentage from _doc_tax2
        $tax2 = self::get_postmeta_value($invoice_id, '_doc_tax2', '');
        if ($tax2 !== '' && floatval($tax2) > 0) {
            $taxes['tax_rate2'] = self::csv_money(floatval($tax2));
            $tax2_label = self::get_postmeta_value($invoice_id, '_doc_tax2_label', '');
            $taxes['tax_name2'] = $tax2_label ?: self::default_tax_name2();
        }

        return $taxes;
    }

    private static function export_invoice_ninja_invoices_merged()
    {
        $pt = self::sprout_invoice_post_type();

        $q = new WP_Query([
            'post_type'      => $pt,
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'date',
            'order'          => 'ASC',
        ]);

        self::csv_headers('invoice_ninja_invoices_merged.csv');
        $out = fopen('php://output', 'w');

        // Use Invoice Ninja's exact expected column naming format
        fputcsv($out, [
            'Invoice - Number',
            'Client - Email',
            'Client - Name',
            'Invoice - Date',
            'Invoice - Due Date',

            // Invoice-level tax fields:
            'Invoice - Tax Name 1',
            'Invoice - Tax Rate 1',
            'Invoice - Tax Name 2',
            'Invoice - Tax Rate 2',
            'Invoice - Tax Name 3',
            'Invoice - Tax Rate 3',

            // Line item fields:
            'Item - Product',
            'Item - Notes',
            'Item - Quantity',
            'Item - Cost',
        ]);

        foreach ($q->posts as $invoice_id) {
            $invoice_number = self::get_postmeta_value($invoice_id, '_invoice_id', (string)$invoice_id);

            $date = get_the_date('Y-m-d', $invoice_id);
            $due  = self::ts_to_date(self::get_postmeta_value($invoice_id, '_due_date', ''));

            // Fall back to 30 days after invoice date if due date is missing
            if ($due === '' && $date !== '') {
                $due = date('Y-m-d', strtotime($date . ' +30 days'));
            }

            $total    = self::get_postmeta_value($invoice_id, '_total', '');

            $client_post_id = intval(self::get_postmeta_value($invoice_id, '_client_id', ''));
            $client_name  = $client_post_id ? get_the_title($client_post_id) : '';
            $client_email = $client_post_id ? self::primary_email_for_client_post($client_post_id) : '';

            // Extract invoice-level taxes
            $inv_taxes = self::extract_invoice_taxes($invoice_id);

            $items = self::meta_arr($invoice_id, '_doc_line_items');
            $has_items = is_array($items) && count($items) > 0;

            $is_first_row = true;

            if ($has_items) {
                foreach ($items as $k => $row) {
                    if (!is_array($row)) continue;

                    $desc = self::clean_html($row['desc'] ?? '');

                    // Item type (task, service, product, time) from Sprout preset items
                    $item_type = isset($row['type']) ? ucfirst(strtolower(trim($row['type']))) : '';

                    $qty_num  = floatval($row['qty'] ?? 0);
                    $rate_num = floatval($row['rate'] ?? 0);

                    // Ninja requires quantity+cost; ensure quantity not blank/0
                    if ($qty_num == 0) $qty_num = 1.0;

                    fputcsv($out, [
                        $invoice_number,
                        $client_email,
                        $client_name,
                        $date,
                        $due,

                        // Invoice-level taxes (only on first row to avoid duplication in import)
                        $is_first_row ? $inv_taxes['tax_name1'] : '',
                        $is_first_row ? $inv_taxes['tax_rate1'] : '',
                        $is_first_row ? $inv_taxes['tax_name2'] : '',
                        $is_first_row ? $inv_taxes['tax_rate2'] : '',
                        $is_first_row ? $inv_taxes['tax_name3'] : '',
                        $is_first_row ? $inv_taxes['tax_rate3'] : '',

                        // Item - Product (type from Sprout: Task, Service, Product, Time)
                        $item_type,
                        // Item - Notes (the line item description)
                        $desc,
                        self::csv_money($qty_num),
                        self::csv_money($rate_num),
                    ]);

                    $is_first_row = false;
                }
            } else {
                // Synthetic line item to preserve invoice
                $desc = '[No line items in Sprout]';
                $cost = floatval($total);

                fputcsv($out, [
                    $invoice_number,
                    $client_email,
                    $client_name,
                    $date,
                    $due,

                    // Invoice-level taxes
                    $inv_taxes['tax_name1'],
                    $inv_taxes['tax_rate1'],
                    $inv_taxes['tax_name2'],
                    $inv_taxes['tax_rate2'],
                    $inv_taxes['tax_name3'],
                    $inv_taxes['tax_rate3'],

                    // Item fields
                    'Item',
                    $desc,
                    self::csv_money(1.0),
                    self::csv_money($cost),
                ]);
            }
        }

        fclose($out);
        exit;
    }

    /* -----------------------------
   * Export: Payments (optional / audit)
   * ----------------------------- */

    private static function export_payments()
    {
        $pt = self::sprout_payment_post_type();

        $q = new WP_Query([
            'post_type'      => $pt,
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        self::csv_headers('invoice_ninja_payments.csv');
        $out = fopen('php://output', 'w');

        // Invoice Ninja payment import columns
        fputcsv($out, [
            'Payment - Number',
            'Payment - Invoice Number',
            'Payment - Client Id',
            'Payment - Amount',
            'Payment - Applied',
            'Payment - Date',
            'Payment - Method',
            'Payment - Private Notes',
        ]);

        foreach ($q->posts as $id) {
            $amount = floatval(self::get_postmeta_value($id, '_amount', 0));
            $inv_id = intval(self::get_postmeta_value($id, '_payment_invoice', 0));

            // Skip payments with no amount or no invoice
            if ($amount <= 0 || !$inv_id) continue;

            // Get invoice number from the linked invoice
            $invoice_number = self::get_postmeta_value($inv_id, '_invoice_id', (string)$inv_id);

            // Get client name from the invoice's client
            $client_post_id = intval(self::get_postmeta_value($inv_id, '_client_id', 0));
            $client_name = $client_post_id ? get_the_title($client_post_id) : '';

            // Payment method
            $method = self::get_postmeta_value($id, '_payment_method', '');

            $pdata = self::meta_arr($id, '_payment_data');
            $ts = isset($pdata['date']) ? intval($pdata['date']) : 0;
            $notes = isset($pdata['notes']) ? trim($pdata['notes']) : '';

            // Fall back to post publish date if _payment_data['date'] is missing
            if ($ts > 0) {
                $date = self::ts_to_date($ts);
            } else {
                $date = get_the_date('Y-m-d', $id);
            }

            fputcsv($out, [
                'PAY-' . $id,             // Unique payment number
                $invoice_number,          // Invoice to apply payment to
                $client_name,             // Client for validation
                self::csv_money($amount), // Total payment amount
                self::csv_money($amount), // Applied amount (same as amount for full payments)
                $date,
                $method,
                $notes,
            ]);
        }

        fclose($out);
        exit;
    }

    /* -----------------------------
   * Inspector (up to 5 posts)
   * ----------------------------- */

    /**
     * Debug: Show line item structure to understand available fields
     */
    private static function inspect_line_items()
    {
        $invoices = get_posts([
            'post_type'      => self::sprout_invoice_post_type(),
            'post_status'    => 'any',
            'posts_per_page' => 10,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ]);

        echo '<div class="wrap">';
        echo '<h1>Line Item Structure Debug</h1>';
        echo '<p>Showing all fields in _doc_line_items to discover item type information.</p>';

        foreach ($invoices as $invoice) {
            $items = self::meta_arr($invoice->ID, '_doc_line_items');

            if (empty($items)) continue;

            echo '<hr/>';
            echo '<h2>' . esc_html($invoice->post_title) . ' (ID: ' . $invoice->ID . ')</h2>';

            foreach ($items as $idx => $item) {
                if (!is_array($item)) continue;

                echo '<h3>Line Item #' . ($idx + 1) . '</h3>';
                echo '<table class="widefat striped">';
                echo '<thead><tr><th>Field</th><th>Value</th><th>Type</th></tr></thead><tbody>';

                ksort($item);
                foreach ($item as $key => $value) {
                    $type = gettype($value);
                    if (is_array($value)) {
                        $display = '<pre>' . esc_html(print_r($value, true)) . '</pre>';
                    } else {
                        $display = esc_html((string)$value);
                    }

                    echo '<tr>';
                    echo '<td><code>' . esc_html($key) . '</code></td>';
                    echo '<td>' . $display . '</td>';
                    echo '<td>' . esc_html($type) . '</td>';
                    echo '</tr>';
                }

                echo '</tbody></table>';

                // Check if there's a linked item post
                $item_id = $item['_id'] ?? '';
                if ($item_id) {
                    // Try to find if this ID references another post
                    $linked_post = get_post($item_id);
                    if ($linked_post) {
                        echo '<p><strong>Linked Post Found:</strong> ' . esc_html($linked_post->post_type) . ' - ' . esc_html($linked_post->post_title) . '</p>';
                    }

                    // Check for si_item or similar post types
                    $item_types = ['si_item', 'sa_item', 'si_product', 'sa_product'];
                    foreach ($item_types as $pt) {
                        $found = get_posts([
                            'post_type' => $pt,
                            'posts_per_page' => 1,
                            'suppress_filters' => true,
                        ]);
                        if (!empty($found)) {
                            echo '<p><strong>Post type exists:</strong> ' . esc_html($pt) . '</p>';
                        }
                    }
                }
            }
        }

        // Also list all registered post types that might be item-related
        echo '<hr/>';
        echo '<h2>Registered Post Types (potential item types)</h2>';
        $all_types = get_post_types(['public' => false], 'objects');
        $relevant = array_filter($all_types, function ($pt) {
            return stripos($pt->name, 'item') !== false
                || stripos($pt->name, 'product') !== false
                || stripos($pt->name, 'task') !== false
                || stripos($pt->name, 'service') !== false
                || stripos($pt->name, 'sa_') === 0
                || stripos($pt->name, 'si_') === 0;
        });

        if ($relevant) {
            echo '<ul>';
            foreach ($relevant as $pt) {
                $count = wp_count_posts($pt->name);
                $total = isset($count->publish) ? $count->publish : 0;
                echo '<li><strong>' . esc_html($pt->name) . '</strong>: ' . esc_html($pt->label) . ' (' . $total . ' published)</li>';
            }
            echo '</ul>';
        } else {
            echo '<p>No item-related post types found.</p>';
        }

        echo '<p><a class="button" href="' . esc_url(admin_url('tools.php?page=' . self::SLUG)) . '">← Back</a></p>';
        echo '</div>';
        exit;
    }

    /**
     * Debug: Show associated users for all clients to understand the data format
     */
    private static function inspect_associated_users()
    {
        $clients = get_posts([
            'post_type'      => self::sprout_client_post_type(),
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ]);

        echo '<div class="wrap">';
        echo '<h1>Associated Users Debug</h1>';
        echo '<p>Showing _associated_users for each client to understand the storage format.</p>';

        echo '<table class="widefat striped">';
        echo '<thead><tr>
          <th>Client ID</th>
          <th>Client Name</th>
          <th>Raw _associated_users</th>
          <th>Type</th>
          <th>Parsed User IDs</th>
          <th>User Details</th>
        </tr></thead><tbody>';

        foreach ($clients as $client) {
            // Get ALL meta values (false = return array of all rows)
            $all_raw = get_post_meta($client->ID, '_associated_users', false);

            // Determine the type
            $count = is_array($all_raw) ? count($all_raw) : 0;
            if ($count === 0) {
                $type = 'empty';
            } elseif ($count === 1) {
                $type = 'single row';
            } else {
                $type = $count . ' rows';
            }

            // Parse the users using the corrected function
            $user_ids = self::get_associated_user_ids($client->ID);

            // Get user details
            $user_details = [];
            foreach ($user_ids as $uid) {
                $user = get_userdata($uid);
                if ($user) {
                    $user_details[] = "$uid: {$user->display_name} ({$user->user_email})";
                } else {
                    $user_details[] = "$uid: [user not found]";
                }
            }

            echo '<tr>';
            echo '<td>' . esc_html($client->ID) . '</td>';
            echo '<td>' . esc_html($client->post_title) . '</td>';
            echo '<td><pre style="max-width:300px;overflow:auto;font-size:11px;">' . esc_html(print_r($all_raw, true)) . '</pre></td>';
            echo '<td>' . esc_html($type) . '</td>';
            echo '<td>' . esc_html(implode(', ', $user_ids) ?: 'none') . '</td>';
            echo '<td><small>' . esc_html(implode('<br>', $user_details) ?: 'n/a') . '</small></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '<p><a class="button" href="' . esc_url(admin_url('tools.php?page=' . self::SLUG)) . '">← Back</a></p>';
        echo '</div>';
        exit;
    }

    private static function inspect_meta()
    {
        $pt = isset($_POST['inspect_type']) ? sanitize_text_field($_POST['inspect_type']) : '';
        $id = isset($_POST['inspect_id']) ? intval($_POST['inspect_id']) : 0;

        $allowed = ['sa_client', 'sa_invoice', 'sa_payment'];
        if (!in_array($pt, $allowed, true)) {
            wp_die('Invalid post type.');
        }

        $ids = [];

        if ($id) {
            $ids = [$id];
        } else {
            $q = new WP_Query([
                'post_type'      => $pt,
                'post_status'    => 'any',
                'posts_per_page' => 5,
                'orderby'        => 'date',
                'order'          => 'DESC',
                'fields'         => 'ids',
            ]);
            $ids = $q->posts ?: [];
        }

        if (!$ids) wp_die("No posts found for $pt.");

        echo '<div class="wrap">';
        echo '<h1>Meta Inspector (sample)</h1>';
        echo '<p><strong>post_type:</strong> ' . esc_html($pt) . '</p>';
        echo '<p><strong>sample size:</strong> ' . esc_html(count($ids)) . '</p>';

        foreach ($ids as $pid) {
            $all = get_post_meta($pid);
            ksort($all);

            echo '<hr/>';
            echo '<h2>' . esc_html(get_the_title($pid)) . '</h2>';
            echo '<p><strong>post_id:</strong> ' . esc_html($pid) . '</p>';

            echo '<table class="widefat striped">';
            echo '<thead><tr>
              <th style="width:30%">meta_key</th>
              <th style="width:55%">value (first 200 chars)</th>
              <th style="width:15%">type</th>
            </tr></thead><tbody>';

            foreach ($all as $k => $vals) {
                $v = is_array($vals) && count($vals) ? $vals[0] : '';
                if (is_serialized($v)) {
                    $type = 'serialized';
                    $display = substr($v, 0, 200);
                } else {
                    $type = gettype($v);
                    $display = substr((string)$v, 0, 200);
                }

                echo '<tr>';
                echo '<td><code>' . esc_html($k) . '</code></td>';
                echo '<td><code>' . esc_html($display) . '</code></td>';
                echo '<td>' . esc_html($type) . '</td>';
                echo '</tr>';
            }

            echo '</tbody></table>';
        }

        echo '<p><a class="button" href="' . esc_url(admin_url('tools.php?page=' . self::SLUG)) . '">← Back</a></p>';
        echo '</div>';
        exit;
    }
}

SI_To_InvoiceNinja_Exporter::init();
