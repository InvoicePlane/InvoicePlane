<?php

if ( ! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * CodeIgniter CRUD Model 2
 * A base model providing CRUD, pagination and validation.
 *
 * Install this file as application/core/MY_Model.php
 *
 * @author        Jesse Terry
 * @copyright     Copyright (c) 2012-2013, Jesse Terry
 *
 * @see          http://developer13.com
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 */
#[AllowDynamicProperties]
class MY_Model extends CI_Model
{
    public $table;

    public $primary_key;

    /** @var int */
    public $default_limit = 15;

    public $page_links;

    public $query;

    /** @var array */
    public $form_values = [];

    public $validation_errors;

    public $total_rows;

    public $date_created_field;

    public $date_modified_field;

    /** @var array */
    public $native_methods = [
        'select',
        'select_max',
        'select_min',
        'select_avg',
        'select_sum',
        'join',
        'where',
        'or_where',
        'where_in',
        'or_where_in',
        'where_not_in',
        'or_where_not_in',
        'like',
        'or_like',
        'not_like',
        'or_not_like',
        'group_by',
        'distinct',
        'having',
        'or_having',
        'order_by',
        'limit',
    ];

    /** @var int */
    public $total_pages = 0;

    /** @var int */
    public $current_page;

    /** @var int */
    public $next_page;

    /** @var int */
    public $previous_page;

    /** @var int */
    public $offset;

    /** @var int */
    public $next_offset;

    /** @var int */
    public $previous_offset;

    /** @var int */
    public $last_offset;

    /** @var int */
    public $id;

    /** @var array */
    public $filter = [];

    /** @var string */
    protected $default_validation_rules = 'validation_rules';

    /** @var array */
    protected $validation_rules;

    /** @var array<string, array<int, string>> the columns of a table by table name, read once by only_known_columns() */
    private array $known_columns = [];

    /**
     * @param string $name
     * @param array  $arguments
     *
     * @return $this
     */
    public function __call($name, $arguments)
    {
        if (mb_substr($name, 0, 7) === 'filter_') {
            $this->filter[] = [mb_substr($name, 7), $arguments];
        } else {
            call_user_func_array([$this->db, $name], $arguments);
        }

        return $this;
    }

    /**
     * Sets CI query object and automatically creates active record query
     * based on methods in child model.
     * $this->model_name->get().
     *
     * @param bool $include_defaults
     *
     * @return $this
     */
    public function get($include_defaults = true)
    {
        if ($include_defaults) {
            $this->set_defaults();
        }

        $this->run_filters();

        $this->query = $this->db->get($this->table);

        $this->filter = [];

        return $this;
    }

    /**
     * Call when paginating results
     * $this->model_name->paginate().
     *
     * @param     $base_url
     * @param int $offset
     * @param int $uri_segment
     */
    public function paginate($base_url, $offset = 0, $uri_segment = 3)
    {
        $this->load->helper('url');
        $this->load->library('pagination');

        $this->offset       = $offset;
        $default_list_limit = $this->mdl_settings->setting('default_list_limit');
        $per_page           = (empty($default_list_limit) ? $this->default_limit : $default_list_limit);

        $this->set_defaults();
        $this->run_filters();

        $this->db->limit($per_page, $this->offset);
        $this->query = $this->db->get($this->table);

        $this->total_rows      = $this->db->query('SELECT FOUND_ROWS() AS num_rows')->row()->num_rows;
        $this->total_pages     = ceil($this->total_rows / $per_page);
        $this->previous_offset = $this->offset - $per_page;
        $this->next_offset     = $this->offset + $per_page;

        $config = [
            'base_url'   => $base_url,
            'total_rows' => $this->total_rows,
            'per_page'   => $per_page,
        ];

        $this->last_offset = ($this->total_pages * $per_page) - $per_page;

        if ($this->config->item('pagination_style')) {
            $config = array_merge($config, $this->config->item('pagination_style'));
        }

        $this->pagination->initialize($config);

        $this->page_links = $this->pagination->create_links();
    }

    /**
     * Function to save an entry to the database.
     */
    public function save($id = null, $db_array = null)
    {
        if ( ! $db_array) {
            $db_array = $this->db_array();
        }

        $datetime = date('Y-m-d H:i:s');

        if ( ! $id) {
            if ($this->date_created_field) {
                if (is_array($db_array)) {
                    $db_array[$this->date_created_field] = $datetime;

                    if ($this->date_modified_field) {
                        $db_array[$this->date_modified_field] = $datetime;
                    }
                } else {
                    $db_array->{$this->date_created_field} = $datetime;

                    if ($this->date_modified_field) {
                        $db_array->{$this->date_modified_field} = $datetime;
                    }
                }
            } elseif ($this->date_modified_field) {
                if (is_array($db_array)) {
                    $db_array[$this->date_modified_field] = $datetime;
                } else {
                    $db_array->{$this->date_modified_field} = $datetime;
                }
            }

            $this->db->insert($this->table, $db_array);

            return $this->db->insert_id();
        }

        if ($this->date_modified_field) {
            if (is_array($db_array)) {
                $db_array[$this->date_modified_field] = $datetime;
            } else {
                $db_array->{$this->date_modified_field} = $datetime;
            }
        }

        $this->db->where($this->primary_key, $id);
        $this->db->update($this->table, $db_array);

        return $id;
    }

    /**
     * Returns an array based on $_POST input matching the ruleset used to
     * validate the form submission.
     *
     * @return array
     */
    public function db_array()
    {
        $db_array = [];

        $validation_rules = $this->{$this->validation_rules}();

        foreach ($this->input->post() as $key => $value) {
            if (array_key_exists($key, $validation_rules)) {
                $db_array[$key] = $value;
            }
        }

        return $db_array;
    }

    /**
     * Deletes a record based on primary key value
     * $this->model_name->delete(5);.
     *
     * @param $id
     */
    public function delete($id)
    {
        $this->db->where($this->primary_key, $id);
        $this->db->delete($this->table);
    }

    /**
     * Returns the CI query result object
     * $this->model_name->get()->result();.
     *
     * @return mixed
     */
    public function result()
    {
        $this->ensure_query_ran();

        return $this->query->result();
    }

    /**
     * Returns the CI query row object
     * $this->model_name->get()->row();.
     *
     * @return mixed
     */
    public function row()
    {
        $this->ensure_query_ran();

        return $this->query->row();
    }

    /**
     * Returns CI query result array
     * $this->model_name->get()->result_array();.
     *
     * @return mixed
     */
    public function result_array()
    {
        $this->ensure_query_ran();

        return $this->query->result_array();
    }

    /**
     * Returns CI query row array
     * $this->model_name->get()->row_array();.
     *
     * @return mixed
     */
    public function row_array()
    {
        $this->ensure_query_ran();

        return $this->query->row_array();
    }

    /**
     * Returns CI query num_rows()
     * $this->model_name->get()->num_rows();.
     *
     * @return mixed
     */
    public function num_rows()
    {
        $this->ensure_query_ran();

        return $this->query->num_rows();
    }

    /**
     * Used to retrieve record by ID and populate $this->form_values.
     *
     * @param int $id
     *
     * @return bool|null
     */
    public function prep_form($id = null)
    {
        if ( ! $_POST && $id) {
            $row = $this->get_by_id($id);

            if ($row) {
                foreach ($row as $key => $value) {
                    $this->form_values[$key] = $value;
                }

                return true;
            }

            return false;
        }

        if ( ! $id) {
            return true;
        }
    }

    /**
     * Retrieves a single record based on primary key value.
     *
     * @param $id
     *
     * @return mixed
     */
    public function get_by_id($id)
    {
        return $this->where($this->primary_key, $id)->get()->row();
    }

    /**
     * Performs validation on submitted form. By default, looks for method in
     * child model called validation_rules, but can be forced to run validation
     * on any method in child model which returns array of validation rules.
     *
     * @param null|string $validation_rules
     *
     * @return mixed
     */
    public function run_validation($validation_rules = null)
    {
        if ( ! $validation_rules) {
            $validation_rules = $this->default_validation_rules;
        }

        foreach (array_keys($_POST) as $key) {
            $this->form_values[$key] = $this->input->post($key);
        }

        if (method_exists($this, $validation_rules)) {
            $this->validation_rules = $validation_rules;

            $this->load->library('form_validation');

            $this->form_validation->set_rules($this->{$validation_rules}());

            $run = $this->form_validation->run();

            $this->validation_errors = validation_errors();

            return $run;
        }
    }

    /**
     * Returns the assigned form value to a form input element.
     *
     * @param string $key
     * @param bool   $escape
     *
     * @return mixed|string
     */
    public function form_value($key, $escape = false)
    {
        $value = $this->form_values[$key] ?? '';

        return $escape ? htmlspecialchars($value) : $value;
    }

    /**
     * @param string $key
     * @param        $value
     */
    public function set_form_value($key, $value)
    {
        $this->form_values[$key] = $value;
    }

    /**
     * @param $id
     */
    public function set_id($id)
    {
        $this->id = $id;
    }

    /**
     * Stops with an error page when the last get()/paginate() query was rejected by the database.
     *
     * With db_debug off CodeIgniter returns false for a rejected query. The accessors used to call a
     * method on it (a fatal and a blank HTTP 500). Answering with an empty result instead would be
     * worse: callers read an empty result as "no such record" (for example "this value is not in use",
     * so it may be deleted). show_error() ends the request with a proper 500 page; CodeIgniter has
     * already logged the database error itself.
     */
    private function ensure_query_ran(): void
    {
        if ($this->query !== false) {
            return;
        }

        log_message('error', get_class($this) . ': the database rejected the query (see the query error logged above)');

        show_error('A database error occurred. The request was stopped; the details are in the application log.', 500);
    }

    /**
     * Drop every key of $db_array that is not a real column of $this->table (CWE-915 / CWE-89): a caller that
     * inserts a request-decoded object or array straight into the database, such as an item row built from
     * posted JSON, would otherwise let an attacker-chosen property name become an identifier in the generated
     * SQL. CodeIgniter's query builder does not escape an identifier containing "(" or "'"
     * (DB_driver::_escape_identifiers()), so such a name can close the column list and append its own VALUES
     * clause, including a subquery. This is opt-in per model (see Mdl_Items::save() / Mdl_Quote_Items::save())
     * rather than applied here automatically, since not every $db_array shape (e.g. a plain scalar) supports it.
     *
     * @param array|object $db_array
     *
     * @return array|object
     */
    protected function only_known_columns($db_array)
    {
        if ( ! is_array($db_array) && ! is_object($db_array)) {
            return $db_array;
        }

        // A caller that passes nothing (null/[]/an empty object) relies on MY_Model::save()'s own
        // "$db_array is falsy -> build it from db_array()" fallback; that must still work exactly as
        // before. What must NOT happen is an attacker turning a real, non-empty payload into that same
        // falsy shape by naming only columns this filter rejects -- save() would then silently build the
        // row from db_array() (whatever the request's own POST fields happen to be) instead of refusing,
        // which is a different and unintended write path, not merely "nothing was saved".
        $had_keys = is_object($db_array) ? get_object_vars($db_array) !== [] : $db_array !== [];
        // list_fields() runs a SHOW COLUMNS query on every call, and an invoice with many items saves each one here.
        $columns = $this->known_columns[$this->table] ??= $this->db->list_fields($this->table);

        if (is_object($db_array)) {
            $filtered = new stdClass();
            foreach ($db_array as $key => $value) {
                if (in_array($key, $columns, true)) {
                    $filtered->{$key} = $value;
                }
            }
            $kept = get_object_vars($filtered) !== [];
        } else {
            $filtered = array_intersect_key($db_array, array_flip($columns));
            $kept     = $filtered !== [];
        }

        if ($had_keys && ! $kept) {
            throw new RuntimeException('only_known_columns(): every key of the supplied $db_array was rejected; refusing to fall through to save()\'s build-from-POST fallback.');
        }

        return $filtered;
    }

    /**
     * Query builder which listens to methods in child model.
     *
     * @param array $exclude
     */
    private function set_defaults($exclude = [])
    {
        $native_methods = $this->native_methods;

        foreach ($exclude as $unset_method) {
            unset($native_methods[array_search($unset_method, $native_methods, true)]);
        }

        foreach ($native_methods as $native_method) {
            $native_method = 'default_' . $native_method;

            if (method_exists($this, $native_method)) {
                $this->{$native_method}();
            }
        }
    }

    private function run_filters()
    {
        foreach ($this->filter as $filter) {
            call_user_func_array([$this->db, $filter[0]], $filter[1]);
        }

        /*
         * Clear the filter array since this should only be run once per model
         * execution
         */
        $this->filter = [];
    }
}
