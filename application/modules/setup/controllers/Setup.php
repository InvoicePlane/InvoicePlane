<?php

if ( ! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/*
 * InvoicePlane
 *
 * @author		InvoicePlane Developers & Contributors
 * @copyright	Copyright (c) 2012 - 2018 InvoicePlane.com
 * @license		https://invoiceplane.com/license.txt
 * @link		https://invoiceplane.com
 */

#[AllowDynamicProperties]
class Setup extends MX_Controller
{
    public int $errors = 0;

    /**
     * Setup constructor.
     */
    public function __construct()
    {
        if (env_bool('DISABLE_SETUP', false)) {
            show_error('The setup is disabled.', 403);
        }

        if (env_bool('SETUP_COMPLETED', false)) {
            show_error('The setup is locked because installation has already been completed.', 403);
        }

        parent::__construct();

        $this->load->library('session');

        // Security: when setup is being re-run on an existing installation
        // (SETUP_COMPLETED is false but users already exist), require an
        // administrator session. This prevents an unauthenticated attacker
        // from re-pointing the database and creating a new administrator
        // during the documented upgrade window (GHSA-gv27-4fgh-73j2).
        // A fresh install with no users is intentionally left unauthenticated
        // so the first administrator can be created.
        $this->requireAdminWhenUsersExist();

        $this->load->helper('file');
        $this->load->helper('directory');
        $this->load->helper('file_security');
        $this->load->helper('url');
        $this->load->helper('language');
        $this->load->helper('trans');
        $this->load->helper('settings');
        $this->load->helper('echo');

        $this->load->model('settings/mdl_settings'); // For get_setting() in echo_helper
        $this->load->model('setup/mdl_setup');

        $this->load->module('layout');

        if ( ! $this->session->userdata('ip_lang')) {
            $this->session->set_userdata('ip_lang', 'english');
        } else {
            set_language($this->session->userdata('ip_lang'));
        }

        $this->lang->load('ip', $this->session->userdata('ip_lang'));
    }

    public function index(): void
    {
        redirect('setup/language');
    }

    public function language(): void
    {
        if ($this->input->post('btn_continue')) {
            $this->session->set_userdata('ip_lang', $this->input->post('ip_lang'));
            $this->session->set_userdata('install_step', 'prerequisites');
            redirect('setup/prerequisites');
        }

        // Reset the session cache
        $this->session->unset_userdata('install_step');
        $this->session->unset_userdata('is_upgrade');

        // Get all languages
        $languages = get_available_languages();
        $this->layout->set('languages', $languages);

        $this->layout->buffer('content', 'setup/language');
        $this->layout->render('setup');
    }

    public function prerequisites(): void
    {
        if ($this->session->userdata('install_step') != 'prerequisites') {
            redirect('setup/language');
        }

        if ($this->input->post('btn_continue')) {
            $this->session->set_userdata('install_step', 'configure_database');
            redirect('setup/configure_database');
        }

        $this->layout->set(
            [
                'basics'    => $this->check_basics(),
                'writables' => $this->check_writables(),
                'errors'    => $this->errors,
            ]
        );

        $this->layout->buffer('content', 'setup/prerequisites');
        $this->layout->render('setup');
    }

    public function configure_database(): void
    {
        if ($this->session->userdata('install_step') != 'configure_database') {
            redirect('setup/prerequisites');
        }

        $setupCompleted = env_bool('SETUP_COMPLETED', false);

        if ($this->input->post('btn_continue')) {
            $this->load_ci_database();

            // This might be an upgrade - check if it is
            if ( ! $this->db->table_exists('ip_versions')) {
                // This appears to be an install
                $this->session->set_userdata('install_step', 'install_tables');
                redirect('setup/install_tables');
            } else {
                // This appears to be an upgrade
                $this->session->set_userdata('is_upgrade', true);
                $this->session->set_userdata('install_step', 'upgrade_tables');
                redirect('setup/upgrade_tables');
            }
        }

        $check_database = null;

        if ($this->input->post('db_hostname')) {
            if ($setupCompleted) {
                $this->errors += 1;
                $check_database = [
                    'message' => 'Setup is locked: configuration changes are disabled after completion.',
                    'success' => false,
                ];
                $this->layout->set('validation_error', $check_database['message']);
            } else {
                // Validate all database configuration parameters before writing
                $validation_result = $this->validate_database_config(
                    $this->input->post('db_hostname'),
                    $this->input->post('db_username'),
                    $this->input->post('db_password'),
                    $this->input->post('db_database'),
                    $this->input->post('db_port')
                );

                if ( ! $validation_result['valid']) {
                    // Set error counter and store validation error
                    $this->errors += 1;
                    $check_database = [
                        'message' => $validation_result['error'],
                        'success' => false,
                    ];
                    $this->layout->set('validation_error', $validation_result['error']);
                } else {
                    $port = sanitize_database_port($validation_result['port']);

                    if ($port === null) {
                        $this->errors += 1;
                        $check_database = [
                            'message' => 'Invalid database port: must be between 1 and 65535.',
                            'success' => false,
                        ];
                        $this->layout->set('validation_error', $check_database['message']);
                    } else {
                        $hostname = sanitize_database_config_value(trim((string) $validation_result['hostname']));
                        $username = sanitize_database_config_value(trim((string) $validation_result['username']));
                        $password = sanitize_database_config_value($validation_result['password']);
                        $database = sanitize_database_config_value(trim((string) $validation_result['database']));

                        $submitted_configuration = [
                            'hostname' => $hostname,
                            'username' => $username,
                            'password' => $password,
                            'database' => $database,
                            'port'     => $port,
                        ];

                        $check_database = $this->check_database($submitted_configuration);

                        if ($check_database['success']) {
                            // Write a new database configuration to the ipconfig.php file
                            $this->write_database_config(
                                $hostname,
                                $username,
                                $password,
                                $database,
                                $port
                            );
                        } else {
                            $this->errors += 1;
                        }
                    }
                }
            }
        }

        if ($check_database === null) {
            $check_database = $this->check_database();
        }

        $this->layout->set('database', $check_database);
        $this->layout->set('errors', $this->errors);
        $this->layout->buffer('content', 'setup/configure_database');
        $this->layout->render('setup');
    }

    public function install_tables(): void
    {
        if ($this->session->userdata('install_step') != 'install_tables') {
            redirect('setup/prerequisites');
        }

        if ($this->input->post('btn_continue')) {
            $this->session->set_userdata('install_step', 'upgrade_tables');
            redirect('setup/upgrade_tables');
        }

        $this->load_ci_database();

        $this->layout->set(
            [
                'success' => $this->mdl_setup->install_tables(),
                'errors'  => $this->mdl_setup->errors,
            ]
        );

        $this->layout->buffer('content', 'setup/install_tables');
        $this->layout->render('setup');
    }

    public function upgrade_tables(): void
    {
        if ($this->session->userdata('install_step') != 'upgrade_tables') {
            redirect('setup/prerequisites');
        }

        if ($this->input->post('btn_continue')) {
            if ( ! $this->session->userdata('is_upgrade')) {
                $this->session->set_userdata('install_step', 'create_user');
                redirect('setup/create_user');
            } else {
                $this->session->set_userdata('install_step', 'calculation_info');
                redirect('setup/calculation_info');
            }
        }

        $this->load_ci_database();

        // Set a new encryption key if none exists
        if (
            env('ENCRYPTION_KEY') === null
            || env('ENCRYPTION_KEY') === ''
        ) {
            $this->set_encryption_key();
        }

        $this->layout->set(
            [
                'success' => $this->mdl_setup->upgrade_tables(),
                'errors'  => $this->mdl_setup->errors,
            ]
        );

        $this->layout->buffer('content', 'setup/upgrade_tables');
        $this->layout->render('setup');
    }

    public function create_user(): void
    {
        if ($this->session->userdata('install_step') != 'create_user') {
            redirect('setup/prerequisites');
        }

        $this->load_ci_database();

        $this->load->model('users/mdl_users');

        $this->load->helper('country');

        if ($this->mdl_users->run_validation()) {
            $db_array              = $this->mdl_users->db_array();
            $db_array['user_type'] = 1;

            $this->mdl_users->save(null, $db_array);

            $this->session->set_userdata('install_step', 'calculation_info');
            redirect('setup/calculation_info');
        }

        $this->layout->set(
            [
                'countries' => get_country_list(trans('cldr')),
                'languages' => get_available_languages(),
            ]
        );
        $this->layout->buffer('content', 'setup/create_user');
        $this->layout->render('setup');
    }

    public function calculation_info(): void
    {
        if ($this->session->userdata('install_step') != 'calculation_info') {
            redirect('setup/prerequisites');
        }

        if ($this->input->post('btn_continue')) {
            $this->session->set_userdata('install_step', 'complete');
            redirect('setup/complete');
        } elseif ($this->input->post('btn_agree')) {
            $this->write_calculation_config();

            $this->session->set_userdata('install_step', 'complete');
            redirect('setup/complete');
        }

        $checkCalculation = $this->check_calculation_config();
        if ($checkCalculation['needs_config'] === false) {
            $this->session->set_userdata('install_step', 'complete');
            redirect('setup/complete');
        }

        $this->layout->set('calculation_check', $checkCalculation);
        $this->layout->buffer('content', 'setup/calculation_info');
        $this->layout->render('setup');
    }

    public function complete(): void
    {
        if ($this->session->userdata('install_step') != 'complete') {
            redirect('setup/prerequisites');
        }

        $this->load_ci_database();
        $users = $this->db->query('SELECT * FROM ip_users');
        if ($users->num_rows() === 0) {
            log_message('error', 'there was already one or more users in the database');
            $this->session->set_flashdata('alert_error', 'Something went wrong, check the log file for errors');
            $this->session->set_userdata('install_step', 'create_user');
            redirect('setup/create_user');
        }

        // Additional tasks after setup is completed
        $this->post_setup_tasks();

        // Check if this is an update or the first install
        // First get all version entries from the database and format them
        $versions = $this->db->query('SELECT * FROM ip_versions');
        if ($versions->num_rows() > 0) {
            foreach ($versions->result() as $row) {
                $data[] = $row;
            }
        }

        // Then check if the first version entry is less than 30 minutes old
        // If yes we assume that the user ran the setup a few minutes ago
        $update = $data[0]->version_date_applied < time() - 1800;

        $this->layout->set('update', $update);

        $this->layout->buffer('content', 'setup/complete');
        $this->layout->render('setup');

        $this->session->sess_destroy();
    }

    private function check_basics(): array
    {
        $checks = [];

        $php_required  = '5.6';
        $php_installed = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

        if ($php_installed < $php_required) {
            $this->errors += 1;

            $checks[] = [
                'message' => sprintf(trans('php_version_fail'), $php_installed, $php_required),
                'success' => 0,
            ];
        } else {
            $checks[] = [
                'message' => trans('php_version_success'),
                'success' => 1,
            ];
        }

        if ( ! ini_get('date.timezone')) {
            $checks[] = [
                'message' => sprintf(trans('php_timezone_fail'), date_default_timezone_get()),
                'success' => 1,
                'warning' => 1,
            ];
        } else {
            $checks[] = [
                'message' => trans('php_timezone_success'),
                'success' => 1,
            ];
        }

        return $checks;
    }

    private function check_writables(): array
    {
        $checks = [];

        $writables = [
            IPCONFIG_FILE,
            UPLOADS_FOLDER,
            UPLOADS_ARCHIVE_FOLDER,
            UPLOADS_CFILES_FOLDER,
            UPLOADS_TEMP_FOLDER,
            UPLOADS_TEMP_MPDF_FOLDER,
            LOGS_FOLDER,
        ];

        foreach ($writables as $writable) {
            $writable_check = [
                'message' => '<code>' . str_replace(FCPATH, '', $writable) . '</code>&nbsp;',
                'success' => 1,
            ];

            if ( ! is_writable($writable)) {
                $writable_check['message'] .= trans('is_not_writable');
                $writable_check['success'] .= 0;

                $this->errors += 1;
            } else {
                $writable_check['message'] .= trans('is_writable');
            }

            $checks[] = $writable_check;
        }

        return $checks;
    }

    /**
     * Load the database connection trough CodeIgniter.
     */
    private function load_ci_database()
    {
        $this->load->database();
    }

    /**
     * Get user-friendly error message for database configuration validation error.
     *
     * @param string $error_code The internal error code from validate_db_config_parameter()
     * @param string $param_type The parameter type (hostname, username, etc.)
     *
     * @return string User-friendly error message
     */
    private function get_validation_error_message(string $error_code, string $param_type): string
    {
        // Map internal error codes to user-friendly messages
        // This prevents exposing internal validation logic to potential attackers
        $messages = [
            'empty_value'             => 'This field is required.',
            'newline_detected'        => 'Invalid format. Please check your input.',
            'null_byte'               => 'Invalid format. Please check your input.',
            'invalid_hostname_format' => 'Invalid hostname format. Please use a valid hostname or IP address.',
            'invalid_username_format' => 'Invalid username format. Only alphanumeric characters, dots, hyphens, underscores, and @ are allowed.',
            'invalid_password_format' => 'Invalid password format. Please check your password.',
            'password_contains_quote' => 'This password contains a single quote ( \' ), which is not supported. Please remove it and try again.',
            'invalid_database_format' => 'Invalid database name format. Only alphanumeric characters, underscores, and hyphens are allowed.',
            'invalid_port'            => 'Invalid port number. Please enter a number between 1 and 65535.',
        ];

        // Return the user-friendly message or a generic error
        return $messages[$error_code] ?? 'Invalid ' . $param_type . ' format.';
    }

    /**
     * Validate database configuration parameters to prevent injection attacks.
     *
     * @param string     $hostname Database hostname
     * @param string     $username Database username
     * @param string     $password Database password
     * @param string     $database Database name
     * @param string|int $port     Database port
     *
     * @return array Array with 'valid' (bool) and validated parameters
     */
    private function validate_database_config(string $hostname, string $username, string $password, string $database, $port): array
    {
        // Validate hostname
        $hostname_validation = validate_db_config_parameter($hostname, 'hostname');
        if ( ! $hostname_validation['valid']) {
            return [
                'valid' => false,
                'error' => $this->get_validation_error_message($hostname_validation['error'], 'hostname'),
            ];
        }

        // Validate username
        $username_validation = validate_db_config_parameter($username, 'username');
        if ( ! $username_validation['valid']) {
            return [
                'valid' => false,
                'error' => $this->get_validation_error_message($username_validation['error'], 'username'),
            ];
        }

        // Validate password (can be empty, but must not contain control characters)
        $password_validation = validate_db_config_parameter($password, 'password');
        if ( ! $password_validation['valid']) {
            return [
                'valid' => false,
                'error' => $this->get_validation_error_message($password_validation['error'], 'password'),
            ];
        }

        // Validate database name
        $database_validation = validate_db_config_parameter($database, 'database');
        if ( ! $database_validation['valid']) {
            return [
                'valid' => false,
                'error' => $this->get_validation_error_message($database_validation['error'], 'database'),
            ];
        }

        // Validate port
        $port_validation = validate_db_config_parameter((string) $port, 'port');
        if ( ! $port_validation['valid']) {
            return [
                'valid' => false,
                'error' => $this->get_validation_error_message($port_validation['error'], 'port'),
            ];
        }

        return [
            'valid'    => true,
            'hostname' => $hostname_validation['sanitized'],
            'username' => $username_validation['sanitized'],
            'password' => $password_validation['sanitized'],
            'database' => $database_validation['sanitized'],
            'port'     => (int) $port_validation['sanitized'],
        ];
    }

    /**
     * Write database configuration to ipconfig.php file.
     *
     * Wraps all database credentials in single quotes with no escaping.
     * phpdotenv performs zero escape-sequence processing inside single-quoted
     * values - every character (\, ", $, ;, #, @, ...) is taken literally
     * until the closing quote. The only character that cannot be stored this
     * way is a literal single quote, which validate_db_config_parameter()
     * rejects before this method ever runs.
     *
     * (Double-quoted phpdotenv values are NOT equivalent: they run a real
     * escape-sequence parser, and an unescaped backslash followed by a
     * character outside "\$fnrtv is a hard parse error for the whole file -
     * single quotes avoid that failure mode entirely.)
     *
     * @param string $hostname Database hostname
     * @param string $username Database username
     * @param string $password Database password (may contain special characters, not a single quote)
     * @param string $database Database name
     * @param int    $port     Database port (default: 3306)
     */
    private function write_database_config(string $hostname, string $username, string $password, string $database, int $port = 3306)
    {
        $config = file_get_contents(IPCONFIG_FILE);

        $config = preg_replace_callback(
            '/^DB_HOSTNAME=.*$/m',
            static fn () => "DB_HOSTNAME='" . $hostname . "'",
            $config
        );
        $config = preg_replace_callback(
            '/^DB_USERNAME=.*$/m',
            static fn () => "DB_USERNAME='" . $username . "'",
            $config
        );
        $config = preg_replace_callback(
            '/^DB_PASSWORD=.*$/m',
            static fn () => "DB_PASSWORD='" . $password . "'",
            $config
        );
        $config = preg_replace_callback(
            '/^DB_DATABASE=.*$/m',
            static fn () => "DB_DATABASE='" . $database . "'",
            $config
        );
        $config = preg_replace_callback(
            '/^DB_PORT=.*$/m',
            static fn () => 'DB_PORT=' . $port,
            $config
        );

        write_file(IPCONFIG_FILE, $config);
    }

    private function check_database(?array $configuration = null): array
    {
        // Reload the ipconfig.php file before resolving env-dependent config
        global $dotenv;
        if (isset($dotenv)) {
            $dotenv->load();
        }

        include APPPATH . 'config/database.php';

        $db = $configuration === null
            ? $db['default']
            : array_merge($db['default'], $configuration);

        $db['autoinit'] = false;
        $db['db_debug'] = false;

        // Check if there is some configuration set
        if (empty($db['hostname'])) {
            $this->errors += 1;

            return [
                'message' => trans('setup_database_message'),
                'success' => false,
            ];
        }

        // Initialize the database connection, turn off automatic error reporting to display connection issues manually
        error_reporting(0);
        $db_object = $this->load->database($db, true);

        // Try to initialize the database connection
        $can_connect = (bool) $db_object->conn_id;

        if ( ! $can_connect) {
            $this->errors += 1;

            return [
                'message' => trans('setup_db_cannot_connect'),
                'success' => false,
            ];
        }

        return [
            'message' => trans('database_properly_configured'),
            'success' => true,
        ];
    }

    /**
     * Set a new encryption key in the ipconfig.php file.
     */
    private function set_encryption_key()
    {
        $length = (env('ENCRYPTION_CIPHER') == 'AES-256' ? 32 : 16);

        if (function_exists('random_bytes')) {
            $key = 'base64:' . base64_encode(random_bytes($length));
        } else {
            $key = 'base64:' . base64_encode(openssl_random_pseudo_bytes($length));
        }

        $config = file_get_contents(IPCONFIG_FILE);
        $config = preg_replace('/ENCRYPTION_KEY=(.*)?/', 'ENCRYPTION_KEY=' . $key, $config);
        write_file(IPCONFIG_FILE, $config);
    }

    private function post_setup_tasks()
    {
        // Set both SETUP_COMPLETED and DISABLE_SETUP to true for security
        // If file write fails, admins will be warned via the security check in Admin_Controller::check_setup_security()
        $config = @file_get_contents(IPCONFIG_FILE);
        if ($config === false) {
            $error = error_get_last();
            log_message('error', trans('log_setup_failed_read_ipconfig') . ': ' . ($error['message'] ?? 'Unknown error'));

            return;
        }

        // Set SETUP_COMPLETED flag
        $config = preg_replace('/^SETUP_COMPLETED\s*=\s*.*$/m', 'SETUP_COMPLETED=true', $config, 1, $count_completed);
        if ($config === null) {
            log_message('error', trans('log_setup_preg_replace_failed_setup_completed'));

            return;
        }
        if ($count_completed === 0) {
            log_message('error', trans('log_setup_flag_not_found_setup_completed'));

            return;
        }

        // Set DISABLE_SETUP flag
        $config = preg_replace('/^DISABLE_SETUP\s*=\s*.*$/m', 'DISABLE_SETUP=true', $config, 1, $count_disable);
        if ($config === null) {
            log_message('error', trans('log_setup_preg_replace_failed_disable_setup'));

            return;
        }
        if ($count_disable === 0) {
            log_message('error', trans('log_setup_flag_not_found_disable_setup'));

            return;
        }

        $result = @write_file(IPCONFIG_FILE, $config);
        if ( ! $result) {
            $error = error_get_last();
            log_message('error', trans('log_setup_failed_write_ipconfig') . ': ' . ($error['message'] ?? 'Unknown error'));
        }
    }

    private function check_calculation_config(): array
    {
        $this->load_ci_database();
        $this->load->model('settings/mdl_versions');

        $current_version = $this->mdl_versions->get_current_version();

        if (version_compare($current_version, '1.6.3', '>=')) {
            // Reload the ipconfig.php
            global $dotenv;
            $dotenv->load();

            $legacy_calc = env('LEGACY_CALCULATION');

            if ($legacy_calc === null) {
                return [
                    'needs_config'  => true,
                    'current_value' => 'not_set',
                    'recommended'   => 'false',
                ];
            }
            if ($legacy_calc === 'true' || $legacy_calc === true) {
                return [
                    'needs_config'  => true,
                    'current_value' => 'true',
                    'recommended'   => 'false',
                ];
            }

            return [
                'needs_config'  => false,
                'current_value' => 'false',
            ];
        }

        return ['needs_config' => false];
    }

    private function write_calculation_config()
    {
        $config = file_get_contents(IPCONFIG_FILE);

        $config .= PHP_EOL . 'LEGACY_CALCULATION=false';

        write_file(IPCONFIG_FILE, $config);
    }

    /**
     * Require administrator authentication when setup is being re-run on an
     * existing installation (users already present in ip_users).
     *
     * A fresh install with no users is intentionally left unauthenticated so
     * the first administrator can be created. When users exist, every setup
     * action requires an authenticated administrator session, preventing an
     * unauthenticated attacker from re-pointing the database and creating a
     * new administrator during the documented upgrade window
     * (GHSA-gv27-4fgh-73j2).
     */
    private function requireAdminWhenUsersExist(): void
    {
        $user = null;
        try {
            $this->load->database();
            $user = $this->db->limit(1)->get('ip_users')->row();
        } catch (Throwable $e) {
            // Database not yet configured or ip_users table does not exist:
            // fresh install, unauthenticated access is required to create
            // the first administrator.
            return;
        }

        if ($user !== null) {
            $userId  = $this->session->userdata('user_id');
            $userType = $this->session->userdata('user_type');
            if ($userId !== '1' || $userType !== '1') {
                // In the testing environment, MY_Exceptions::show_error() throws
                // a RuntimeException that the test harness observes as a 403.
                show_error('Setup requires administrator authentication.', 403);
            }
        }
    }
}
