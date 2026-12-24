<?php
namespace PaynetEasy\WoocommerceGateway;

use PaynetEasy\PaynetEasyApi\Transport\Response;

class WordPressPlugin
{
    /**
     * Version of the transactions table and the option that stores it
     */
    const DB_VERSION                = '2';
    const DB_VERSION_OPTION         = 'payneteasy_db_version';

    public static function get_table()
    {
        global $wpdb;

        return $wpdb->prefix.'payneteasy_transactions';
    }

    private static function get_schema()
    {
        global $wpdb;

        $collate = '';

        if ( $wpdb->has_cap( 'collation' ) ) {
            $collate = $wpdb->get_charset_collate();
        }

        $table                      = self::get_table();

        return "CREATE TABLE $table (
`transaction_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) NOT NULL DEFAULT '0',
  `paynet_order_id` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT 'Order id assigned to the order by PaynetEasy',
  `mode` enum('production','sandbox') NOT NULL DEFAULT 'production',
  `operation` varchar(255) NOT NULL DEFAULT '',
  `transaction_type` enum('sale','reversal','capture','preauth','return','chargeback') NOT NULL DEFAULT 'sale' COMMENT 'Transaction type',
  `integration_method` enum('inline','form') NOT NULL DEFAULT 'inline' COMMENT 'The method to show card form',
  `payment_method` varchar(32) NOT NULL DEFAULT '',
  `state` enum('new','processing','done') NOT NULL DEFAULT 'new' COMMENT 'State of transaction',
  `status` enum('new','processing','approved','declined','filtered','error') NOT NULL DEFAULT 'new',
  `date_create` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  `date_update` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  `login` varchar(255) NOT NULL DEFAULT '',
  `end_point` varchar(255) DEFAULT '' COMMENT 'Merchant end point',
  `end_point_group` varchar(255) DEFAULT '',
  `gateway_url` varchar(255) NOT NULL DEFAULT '',
  `html` text COMMENT 'html data from paynet',
  `callback_data` text COMMENT 'Data of payment when payment done (callback data)',
  `errors` text,
  PRIMARY KEY (`transaction_id`),
  KEY `order_id` (`order_id`),
  KEY `paynet_order_id` (`paynet_order_id`),
  KEY `state` (`state`)
) $collate";
    }

    /**
     * Full path to wordpress plugin
     * @var string
     */
    protected $plugin_file_name;
    /**
     * @var string
     */
    protected $plugin_basename;
    /**
     * @var string
     */
    protected $plugin_dir;
    /**
     * @var string
     */
    protected $plugin_url;
    /**
     * @var string
     */
    protected $version;

    /**
     * Plugin constructor.
     * @param string $plugin_file_name
     * @param string $version
     */
    public function __construct($plugin_file_name, $version)
    {
        $this->plugin_file_name     = $plugin_file_name;
        $this->plugin_dir           = dirname($this->plugin_file_name);
        $this->plugin_basename      = plugin_basename($plugin_file_name);
        $this->version              = $version;
        $this->plugin_url           = plugin_dir_url($this->plugin_file_name);

        $GLOBALS['PaynetEasyWoocommerceGateway'] = $this;
    }

    public function init()
    {
        $this->define_locale();
        $this->define_admin_hooks();
        $this->define_public_hooks();
        $this->define_woocommerce_hooks();
    }

    public function plugin_basename()
    {
        return $this->plugin_basename;
    }

    public function plugin_dir()
    {
        return $this->plugin_dir;
    }

    public function plugin_url()
    {
        return $this->plugin_url;
    }

    public function plugin_file_name()
    {
        return $this->plugin_file_name;
    }

    public function define_woocommerce_hooks()
    {
        $this->wp_add_filter('woocommerce_payment_gateways', [$this, 'on_payment_gateways']);
        $this->wp_add_filter('woocommerce_cancel_unpaid_order', [$this, 'on_cancel_unpaid_order'], 10, 2);
    }

    /**
     * WooCommerce cancels unpaid orders after the hold stock time. An order is kept when
     * a payment of this module may have been charged or may still be made:
     * - a direct card sale without an answer (its result is not known, the merchant decides);
     * - a sale the lookup by the order number found unmatched (left to the merchant);
     * - an attempt younger than the hold stock time (at least 1 hour).
     * An older payment form that is still open is not kept: an abandoned form would block
     * the order for ever. A late approval of a cancelled order gets a merchant note.
     *
     * @param bool  $cancel
     * @param mixed $order
     *
     * @return bool
     */
    public function on_cancel_unpaid_order($cancel, $order = null)
    {
        if(!$cancel || !is_object($order) || !method_exists($order, 'get_id'))
        {
            return $cancel;
        }

        global $wpdb;

        $suppress                   = null;
        $rows                       = null;
        $checked                    = false;

        try
        {
            $order_id               = (int) $order->get_id();

            if($order_id <= 0)
            {
                return $cancel;
            }

            $suppress               = $wpdb->suppress_errors(true);
            $table                  = self::get_table();
            $rows                   = $wpdb->get_results($wpdb->prepare
            (
                "SELECT transaction_id, integration_method, paynet_order_id, state, date_create FROM `$table`"
                ." WHERE order_id = %d AND transaction_type = 'sale' AND state IN ('new', 'processing')",
                $order_id
            ), ARRAY_A);
            $checked                = $wpdb->last_error === '' && is_array($rows);
        }
        catch (\Throwable $exception)
        {
            $checked                = false;
        }
        finally
        {
            if($suppress !== null)
            {
                $wpdb->suppress_errors($suppress);
            }
        }

        // The check failed: only an order paid with this module is kept
        if(!$checked)
        {
            return method_exists($order, 'get_payment_method') && (string) $order->get_payment_method() === 'payneteasy' ? false : $cancel;
        }

        $hold_minutes               = (int) get_option('woocommerce_hold_stock_minutes');
        $young_seconds              = max(HOUR_IN_SECONDS, $hold_minutes * 60);

        foreach($rows as $row)
        {
            // Stored in the time zone of PHP, as the module writes and reads it
            $created                = empty($row['date_create']) ? false : strtotime($row['date_create']);
            $without_answer         = $row['integration_method'] === 'inline' && $row['state'] === 'processing'
                                      && (string) $row['paynet_order_id'] === '0';

            if($without_answer
               || ($created !== false && $created > 0 && time() - $created < $young_seconds)
               || (method_exists($order, 'get_meta') && $order->get_meta(WCIntegration::UNMATCHED_SALE_META.$row['transaction_id'])))
            {
                return false;
            }
        }

        return $cancel;
    }

    public function on_payment_gateways($gateways)
    {
        $gateways[]                 = 'PaynetEasy\\WoocommerceGateway\\Gateway';

        return $gateways;
    }

    public function on_plugins_loaded()
    {
        self::upgrade_schema();
    }

    /**
     * Brings the transactions table of an earlier plugin version up to date.
     * Runs once per table version; a failed update is tried again an hour later.
     */
    public static function upgrade_schema()
    {
        global $wpdb;

        if((string) get_option(self::DB_VERSION_OPTION) === self::DB_VERSION || get_transient(self::DB_VERSION_OPTION.'_wait'))
        {
            return;
        }

        $table                      = self::get_table();
        $done                       = false;
        $suppress                   = $wpdb->suppress_errors(true);

        try
        {
            $column                 = $wpdb->get_row("SHOW COLUMNS FROM `$table` LIKE 'transaction_type'", ARRAY_A);

            if(empty($column['Type']))
            {
                // No table yet: it is created by the activation
                $done               = false;
            }
            elseif(stripos($column['Type'], "'chargeback'") !== false)
            {
                $done               = true;
            }
            else
            {
                // Version 2: the transaction type "chargeback"
                $done               = false !== $wpdb->query
                (
                    "ALTER TABLE `$table` MODIFY `transaction_type`"
                    ." enum('sale','reversal','capture','preauth','return','chargeback') NOT NULL DEFAULT 'sale' COMMENT 'Transaction type'"
                );
            }
        }
        catch (\Throwable $exception)
        {
            $done                   = false;
        }

        $wpdb->suppress_errors($suppress);

        if($done)
        {
            update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
        }
        else
        {
            set_transient(self::DB_VERSION_OPTION.'_wait', 1, HOUR_IN_SECONDS);
        }
    }

    /**
     * @return $this
     */
    public function define_locale()
    {
        load_plugin_textdomain
        (
            'paynet-easy-gateway',
            false,
            dirname($this->plugin_basename).'/languages/'
        );

        return $this;
    }

    /**
     * @return $this
     */
    public function define_admin_hooks()
    {
        register_activation_hook($this->plugin_file_name, [$this, 'on_activate']);
        register_deactivation_hook($this->plugin_file_name, [$this, 'on_deactivate']);
        register_uninstall_hook($this->plugin_file_name, self::class.'::on_uninstall');

        $this->wp_add_action('plugins_loaded', [$this, 'on_plugins_loaded']);

        return $this;
    }

    public function define_public_hooks()
    {
        //add_filter('do_parse_request', [$this, 'on_parse_request']);
        add_filter('template_include', [$this, 'on_template_include']);
    }

    public function on_activate()
    {
        if (!current_user_can('activate_plugins'))
        {
            return;
        }

        global $wpdb;

        $table_name                 = self::get_table();

        if($wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name) {
            delete_transient(self::DB_VERSION_OPTION.'_wait');
            self::upgrade_schema();
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        dbDelta(self::get_schema());

        if($wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name) {
            update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
        }

        return;
    }

    public function on_deactivate()
    {
        if (!current_user_can('activate_plugins'))
        {
            return;
        }

    }

    static public function on_uninstall()
    {
        if (!current_user_can('activate_plugins'))
        {
            return;
        }

        global $wpdb;

        $wpdb->query('DROP TABLE IF EXISTS '.self::get_table());

        delete_option(self::DB_VERSION_OPTION);
    }

    public function on_parse_request($bool, \WP $wp)
    {
        if(empty($bool))
        {
            return false;
        }

        if(empty($_REQUEST[PAYNET_EASY_PAGE]))
        {
            return false;
        }

        return true;
    }

    /**
     * @param $template
     * @return string
     */
    public function on_template_include($template)
    {
        if(empty($_REQUEST[PAYNET_EASY_PAGE]))
        {
            return $template;
        }

        $gateway                    = null;

        try
        {
            $gateway                = new Gateway();
            $transaction            = $gateway->handle_progress();
            $redirect               = null;

            // No payment in progress for this customer: show the page as usual
            if($transaction === null)
            {
                return $template;
            }

            // A sale without an answer waits for the callback: nothing to ask the gateway about
            if($transaction->isWithoutAnswer())
            {
                return $this->message_template(WCIntegration::TEXT_UNKNOWN, false);
            }

            // If transaction is done
            if(false === $transaction->isProcessing() || $transaction->isRedirect())
            {
                $redirect           = $gateway->define_redirect_for_transaction($transaction);

                if($transaction->isDeclined() || $transaction->isError())
                {
                    $gateway->add_customer_notice(WCIntegration::TEXT_DECLINED);
                }

                if($redirect !== null)
                {
                    wp_redirect($redirect);
                }

                return $template;
            }

            // Show HTML for 3D if needed
            if(!empty($transaction->getHtml()))
            {
                // reset any WP posts
                unset($GLOBALS['post']);

                set_query_var('payneteasy_transaction', $transaction);

                return $this->plugin_dir.'/templates/show_html.php';
            }
        }
        catch (\Throwable $exception)
        {
            // The customer gets a page of the shop with a fixed text, not a server error
            if($gateway !== null)
            {
                $gateway->log_failure('Progress page', $exception);
            }

            return $this->message_template(WCIntegration::TEXT_UNKNOWN, false);
        }

        // The window of the order was taken by another request: the page asks again soon
        return $this->message_template(WCIntegration::TEXT_PROCESSING, true,
            $gateway->is_order_window_taken() ? 3 : 30);
    }

    /**
     * The progress page with one of the fixed texts for the customer
     *
     * @param string $text  One of the WCIntegration::TEXT_* constants
     * @param bool   $wait     TRUE if the page reloads itself to ask for the result
     * @param int    $seconds  Seconds before the page reloads itself
     *
     * @return string
     */
    protected function message_template($text, $wait, $seconds = 30)
    {
        // reset any WP posts
        unset($GLOBALS['post']);

        set_query_var('payneteasy_text', WCIntegration::customerText($text));
        set_query_var('payneteasy_wait', $wait ? 1 : 0);
        set_query_var('payneteasy_wait_seconds', max(3, min(30, (int) $seconds)));

        if($wait)
        {
            // including jquery
            wp_enqueue_script('jquery');
        }

        return $this->plugin_dir.'/templates/progress.php';
    }

    /**
     * @return PaymentTransaction
     * @throws \Exception
     */
    public function on_progress()
    {
        if(empty($_REQUEST['transaction_id']))
        {
            throw new \Exception('The transaction id is undefined');
        }

        // Create gate
        $gateway                    = new Gateway();
        return $gateway->handle_progress($_REQUEST['transaction_id']);
    }

    public function run()
    {

    }

    /**
     * Alias for add_filter
     *
     * @param string   $tag             The name of the filter to hook the $function_to_add callback to.
     * @param callable $function_to_add The callback to be run when the filter is applied.
     * @param int      $priority        Optional. Used to specify the order in which the functions
     *                                  associated with a particular action are executed. Default 10.
     *                                  Lower numbers correspond with earlier execution,
     *                                  and functions with the same priority are executed
     *                                  in the order in which they were added to the action.
     * @param int      $accepted_args   Optional. The number of arguments the function accepts. Default 1.
     *
     * @return $this
     */
    public function wp_add_action($tag, $function_to_add, $priority = 10, $accepted_args = 1)
    {
        return $this->wp_add_filter($tag, $function_to_add, $priority, $accepted_args);
    }

    /**
     * Hook a function or method to a specific filter action.
     *
     * @param string   $tag             The name of the filter to hook the $function_to_add callback to.
     * @param callable $function_to_add The callback to be run when the filter is applied.
     * @param int      $priority        Optional. Used to specify the order in which the functions
     *                                  associated with a particular action are executed. Default 10.
     *                                  Lower numbers correspond with earlier execution,
     *                                  and functions with the same priority are executed
     *                                  in the order in which they were added to the action.
     * @param int      $accepted_args   Optional. The number of arguments the function accepts. Default 1.
     *
     * @return $this
     */
    public function wp_add_filter($tag, $function_to_add, $priority = 10, $accepted_args = 1)
    {
        add_filter($tag, $function_to_add, $priority, $accepted_args);

        return $this;
    }
}