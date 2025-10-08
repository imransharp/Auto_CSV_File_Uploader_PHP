<?php
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', 1);

defined('BASEPATH') OR exit('No direct script access allowed');

#[AllowDynamicProperties]
class CSVProcessor extends CI_Controller {
    private $secret_key = "";
    private $data_path  = "";   // <-- will be set from config

    public function __construct() {
        parent::__construct();
        $this->load->database(); // load DB connection

        // Load your config file: application/config/file_processor.php
        // you may load with second param TRUE to keep it grouped, but here we use the direct item access.
        // $this->config->load('file_processor', TRUE);
        // $cfg = $this->config->item('file_processor');
        $this->config->load('file_processor');
        $path = $this->config->item('upload_folder_path');
        // Load config

       // Read upload_folder_path from config; fallback to default if missing
        if (!empty($path) && !empty($path['upload_folder_path'])) {
            $path = $path['upload_folder_path'];
        } else {
            // fallback - keep this as safe default for local dev
            //$path = 'D:/*';
            log_message('error', 'file_processor config missing upload_folder_path; ');
        }        

        # Todo: Make sure the network path is accessible.
        // Normalize slashes (only forward → system separator)
        $normalized_path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);

        // Ensure trailing slash
        $this->data_path = rtrim($normalized_path, '/\\') . DIRECTORY_SEPARATOR;

        // Debug
        echo "<p><strong>Using data path:</strong> " . htmlspecialchars($this->data_path) . "</p>";                

    }

    public function run()
    {
        try {
            // ✅ 1. Token verification
            $token = $this->input->get('token');
            if ($token !== $this->secret_key) {
                show_error('Unauthorized access', 403);
                return;
            }

            // ✅ 2. Resolve and validate path
            $path = $this->data_path;
            echo "<p><strong>Upload Path:</strong> " . htmlspecialchars($path) . "</p>";

            if (!is_dir($path)) {
                throw new Exception("Invalid folder path: $path — Please verify data_path in config.");

            }

            // ✅ 3. Get CSV files
            $files = glob($path . "*.csv");
            if (empty($files)) {
                echo "<p style='color:orange'>⚠️ No CSV files found in: " . htmlspecialchars($path) . "</p>";
                return;
            }

            echo "<p><strong>Files found:</strong><br>" . implode('<br>', array_map('basename', $files)) . "</p>";

            // ✅ 4. Pick oldest file
            $file = $this->get_oldest_file();
            if (!$file) {
                echo "<p style='color:red'>❌ No valid CSV file found to process.</p>";
                return;
            }

            $filename = basename($file);
            echo "<p><strong>Processing file:</strong> " . htmlspecialchars($filename) . "</p>";

            // ✅ 5. Determine table from mapping
            $table = $this->get_table_for_file($filename);
            if (!$table) {
                echo "<p style='color:red'>⚠️ No table mapping found for this file: " . htmlspecialchars($filename) . "</p>";
                return;
            }

            echo "<p><strong>Target Table:</strong> " . htmlspecialchars($table) . "</p>";

            // ✅ 6. Start new job log
            $job_id = $this->start_new_job($file);
            if (!$job_id) {
                throw new Exception("Failed to create job entry for " . htmlspecialchars($filename));
            }            

            // ✅ 7. Process the file            
            try {
                $this->handle_file_by_type($filename, $file, $table, $job_id);
            } catch (Exception $e) {
                $this->mark_job_failed($job_id, $e->getMessage());
                throw $e; // will bubble to main catch
            }

            echo "<p style='color:green'>✅ File processed successfully: " . htmlspecialchars($filename) . "</p>";

            // ✅ Mark success in DB
            echo "File job id: " . htmlspecialchars($job_id) . "<br>";
            $this->mark_job_completed($job_id, "File processed successfully: {$filename}");           

            // ✅ Move to processed folder
            $this->move_to_processed_folder($file);

            
        } catch (Exception $e) {
            // ✅ Centralized error handling
            $message = "Error in file processing: " . $e->getMessage();
            echo "<p style='color:red'>❌ " . htmlspecialchars($message) . "</p>";
            log_message('error', $message);
        }
    }


    public function index() {
        
        echo "<strong>Data path:</strong> " . htmlspecialchars($this->data_path) . "<br>";
    }

    // ... Helper methods ...

    private function move_to_processed_folder(string $file): void
    {
        // Always use absolute paths
        $source = realpath($file);

        if (!$source || !file_exists($source)) {
            log_message('error', "❌ Source file not found: {$file}");
            return;
        }

        $processedDir = rtrim($this->data_path, '/\\') . DIRECTORY_SEPARATOR . 'processed' . DIRECTORY_SEPARATOR;

        if (!is_dir($processedDir)) {
            if (!mkdir($processedDir, 0777, true)) {
                log_message('error', "❌ Failed to create processed directory: {$processedDir}");
                return;
            }
        }

        $destination = $processedDir . basename($source);

        // Try moving file
        if (@rename($source, $destination)) {
            log_message('info', "✅ Moved file to processed folder: {$destination}");
        } else {
            $error = error_get_last();
            log_message('error', "❌ Failed to move file from {$source} to {$destination}: " . ($error['message'] ?? 'unknown error'));
        }
    }


    private function mark_job_completed(int $job_id, string $message = 'Processed successfully'): void
    {
        $this->db->where('id', $job_id);
        $this->db->update('table', [
            'col'       => 'done',
            'error_message'      => $message,
            'updated_at' => date('Y-m-d H:i:s')
        ]);

        log_message('info', "✅ Job {$col} marked as completed.");
    }


    public function mark_job_failed($job_id, $error_message)
    {
        try {
            // Safety: ensure job_id is numeric
            if (!is_numeric($job_id)) {
                log_message('error', "Invalid job_id passed to mark_job_failed: " . print_r($job_id, true));
                return false;
            }

            $data = [
                'status'       => 'failed',
                'error_message'=> substr($error_message, 0, 1000), // truncate if message too long
                'end_time'     => date('Y-m-d H:i:s')
            ];

            $this->db->where('id', $job_id);
            $this->db->update('table', $data);

            log_message('error', "❌ Job ID $job_id marked as FAILED. Error: " . $error_message);
            return true;

        } catch (Exception $e) {
            log_message('error', 'Exception in mark_job_failed: ' . $e->getMessage());
            return false;
        }
    }



    /**
     * Dispatch to the right handler based on file type.
     */
    private function handle_file_by_type($filename, $file, $table, $job_id)
    {
        if (stripos($filename, 'ACCT_CHG') !== false) 
        {
            $this->process_acct_chg($file, $table, $job_id);
        } 
        elseif (stripos($filename, 'ACCT_DISC') !== false) 
        {
            $this->process_acct_disc($file, $table, $job_id);
        } 
        elseif (stripos($filename, 'ACCT_DOR') !== false) 
        {
            $this->process_acct_dor($file, $table, $job_id);
        } 
        elseif (stripos($filename, 'ACCT_GCR') !== false) 
        {
            $this->process_acct_gcr($file, $table, $job_id);
        }
        elseif (stripos($filename, 'ACCT_MTD') !== false) 
        {
            $this->process_acct_mtd($file, $table, $job_id);
        } 
        elseif (stripos($filename, 'ACCT_NET_REV') !== false) 
        {
            $this->process_acct_Net_Rev($file, $table, $job_id);
        } 
        elseif (stripos($filename, 'ACCT_PAY') !== false) 
        {
            $this->process_acct_pay($file, $table, $job_id);
        } 
        elseif (stripos($filename, 'ACCT_SUBSCRIBER_BASE') !== false) 
        {
            $this->process_acct_subscriber_base($file, $table, $job_id);
        } 
        else 
        {
            echo "<p style='color:red'>No handler found for this file type.</p>";
            $this->update_job_status($job_id, 'error', 'No handler for file type');
            return;
        }
    }

    /**
     * Handles ACCT_CHG files
     */
    private function process_acct_chg($file, $table, $job_id)
    {
        try {
            echo "<p>🔹 Processing ACCT_CHG file...</p>";
                 
            // Step 1: Parse CSV
            $csv_data = $this->process_file($file);
            if ($csv_data === false) throw new Exception("Failed to parse CSV.");

            // Step 2: Fetch active users (if needed)
            $users = $this->get_active_users();
            
            // Step 3: Combine
            $combined = $this->combine_data($csv_data['preview'], $users);

            // Step 4: Insert into table
            // var_dump($combined);
            // var_dump($table);
            $ok = $this->insert_rows_to_table($combined, $table, $job_id);
            if (!$ok) {
                // mark job failed
                $this->update_job_status($job_id, 'error', "Insert failed for {$table}");
                return;
            }
            $this->update_job_status($job_id, 'done', "Inserted " . count($combined) . " rows");

           
        } catch (Exception $e) {
            log_message('error', "ACCT_CHG Error: " . $e->getMessage());
            $this->update_job_status($job_id, 'error', $e->getMessage());
            echo "<p style='color:red'>Error: " . htmlspecialchars($e->getMessage()) . "</p>";
        }
    }

    /**
     * Handles ACCT_DISC files
     */
    private function process_acct_disc($file, $table, $job_id)
    {
        try {
            echo "<p>🔹 Processing ACCT_DISC file...</p>";
            // Step 0: Start a new job        
            
            
            // Step 1: Parse CSV
            $csv_data = $this->process_file($file);
            if ($csv_data === false) throw new Exception("Failed to parse CSV.");

            // Step 2: Fetch active users (if needed)
            $users = $this->get_active_users();
            
            // Step 3: Combine
            $combined = $this->combine_data($csv_data['preview'], $users);

            // Step 4: Insert into table
            $ok = $this->insert_rows_to_table($combined, $table, $job_id);
            if (!$ok) {
                // mark job failed
                $this->update_job_status($job_id, 'error', "Insert failed for {$table}");
                return;
            }
            $this->update_job_status($job_id, 'done', "Inserted " . count($combined) . " rows");
            echo "<p style='color:green'>✅ ACCT_DIS file processed successfully.</p>";

        } catch (Exception $e) {
            log_message('error', "ACCT_Dis Error: " . $e->getMessage());
            $this->update_job_status($job_id, 'error', $e->getMessage());
            echo "<p style='color:red'>Error: " . htmlspecialchars($e->getMessage()) . "</p>";
        }
    }

    /**
     * Handles ACCT_DOR files
     */
    private function process_acct_dor($file, $table, $job_id)
    {
        try {
            echo "<p>🔹 Processing ACCT_DOR file...</p>";
            // Step 0: Start a new job 
                    
            // Step 1: Parse CSV
            $csv_data = $this->process_file($file);
            if ($csv_data === false) throw new Exception("Failed to parse CSV.");

            // Step 2: Fetch active users (if needed)
            $users = $this->get_active_users();
            
            // Step 3: Combine
            $combined = $this->combine_data($csv_data['preview'], $users);

            // Step 4: Insert into table
            $ok = $this->insert_rows_to_table($combined, $table, $job_id);
            if (!$ok) {
                // mark job failed
                $this->update_job_status($job_id, 'error', "Insert failed for {$table}");
                return;
            }
            $this->update_job_status($job_id, 'done', "Inserted " . count($combined) . " rows");

            echo "<p style='color:green'>✅ ACCT_DOR file processed successfully.</p>";

        } catch (Exception $e) {
            log_message('error', "ACCT_dor Error: " . $e->getMessage());
            $this->update_job_status($job_id, 'error', $e->getMessage());
            echo "<p style='color:red'>Error: " . htmlspecialchars($e->getMessage()) . "</p>";
        }
    }


    /**
     * Handles ACCT_GCR files
     */
    private function process_acct_gcr($file, $table, $job_id)
    {
        try {
            echo "<p>🔹 Processing ACCT_GCR file...</p>";
                        
            // Step 1: Parse CSV
            $csv_data = $this->process_file($file);
            if ($csv_data === false) throw new Exception("Failed to parse CSV.");

            // Step 2: Fetch active users (if needed)
            $users = $this->get_active_users();
            
            // Step 3: Combine
            $combined = $this->combine_data($csv_data['preview'], $users);

            // Step 4: Insert into table
            // $this->insert_rows_to_table($combined, $table, $job_id);

            $ok = $this->insert_rows_to_table($combined, $table, $job_id);
            if (!$ok) {
                // mark job failed
                $this->update_job_status($job_id, 'error', "Insert failed for {$table}");
                return;
            }
            $this->update_job_status($job_id, 'done', "Inserted " . count($combined) . " rows");

            echo "<p style='color:green'>✅ ACCT_GCR file processed successfully.</p>";

        } catch (Exception $e) {
            log_message('error', "ACCT_gcr Error: " . $e->getMessage());
            $this->update_job_status($job_id, 'error', $e->getMessage());
            echo "<p style='color:red'>Error: " . htmlspecialchars($e->getMessage()) . "</p>";
        }
    }

      /**
     * Handles ACCT_MTD files
     */
    private function process_acct_mtd($file, $table, $job_id)
    {
        try {
            echo "<p>🔹 Processing ACCT_mtd file...</p>";
            // Step 0: Start a new job 
                    
            // Step 1: Parse CSV
            $csv_data = $this->process_file($file);
            if ($csv_data === false) throw new Exception("Failed to parse CSV.");

            // Step 2: Fetch active users (if needed)
            $users = $this->get_active_users();
            
            // Step 3: Combine
            $combined = $this->combine_data($csv_data['preview'], $users);

            // Step 4: Insert into table
            $ok = $this->insert_rows_to_table($combined, $table, $job_id);
            if (!$ok) {
                // mark job failed
                $this->update_job_status($job_id, 'error', "Insert failed for {$table}");
                return;
            }
            $this->update_job_status($job_id, 'done', "Inserted " . count($combined) . " rows");

            echo "<p style='color:green'>✅ ACCT_mtd file processed successfully.</p>";

        } catch (Exception $e) {
            log_message('error', "ACCT_mtd Error: " . $e->getMessage());
            $this->update_job_status($job_id, 'error', $e->getMessage());
            echo "<p style='color:red'>Error: " . htmlspecialchars($e->getMessage()) . "</p>";
        }
    }


    /**
     * Handles ACCT_Net_Rev files
     */
    private function process_acct_Net_Rev($file, $table, $job_id)
    {
        try {
            echo "<p>🔹 Processing ACCT_Net_Rev file...</p>";
            // Step 0: Start a new job 
                    
            // Step 1: Parse CSV
            $csv_data = $this->process_file($file);
            if ($csv_data === false) throw new Exception("Failed to parse CSV.");

            // Step 2: Fetch active users (if needed)
            $users = $this->get_active_users();
            
            // Step 3: Combine
            $combined = $this->combine_data($csv_data['preview'], $users);

            // Step 4: Insert into table
            $ok = $this->insert_rows_to_table($combined, $table, $job_id);
            if (!$ok) {
                // mark job failed
                $this->update_job_status($job_id, 'error', "Insert failed for {$table}");
                return;
            }
            $this->update_job_status($job_id, 'done', "Inserted " . count($combined) . " rows");

            echo "<p style='color:green'>✅ ACCT_Net_Rev file processed successfully.</p>";

        } catch (Exception $e) {
            log_message('error', "ACCT_Net_Rev Error: " . $e->getMessage());
            $this->update_job_status($job_id, 'error', $e->getMessage());
            echo "<p style='color:red'>Error: " . htmlspecialchars($e->getMessage()) . "</p>";
        }
    }

     /**
     * Handles ACCT_PAY files
     */
    private function process_acct_pay($file, $table, $job_id)
    {
        try {
            echo "<p>🔹 Processing ACCT_pay file...</p>";
            // Step 0: Start a new job 
                    
            // Step 1: Parse CSV
            $csv_data = $this->process_file($file);
            if ($csv_data === false) throw new Exception("Failed to parse CSV.");

            // Step 2: Fetch active users (if needed)
            $users = $this->get_active_users();
            
            // Step 3: Combine
            $combined = $this->combine_data($csv_data['preview'], $users);

            // Step 4: Insert into table
            $ok = $this->insert_rows_to_table($combined, $table, $job_id);
            if (!$ok) {
                // mark job failed
                $this->update_job_status($job_id, 'error', "Insert failed for {$table}");
                return;
            }
            $this->update_job_status($job_id, 'done', "Inserted " . count($combined) . " rows");

            echo "<p style='color:green'>✅ ACCT_pay file processed successfully.</p>";

        } catch (Exception $e) {
            log_message('error', "ACCT_pay Error: " . $e->getMessage());
            $this->update_job_status($job_id, 'error', $e->getMessage());
            echo "<p style='color:red'>Error: " . htmlspecialchars($e->getMessage()) . "</p>";
        }
    }


    /**
     * Handles ACCT_SUBSCRIBER_BASE files
     */
    private function process_acct_subscriber_base($file, $table, $job_id)
    {
        try {
            echo "<p>🔹 Processing ACCT_subscriber_base file...</p>";
            // Step 0: Start a new job 
                    
            // Step 1: Parse CSV
            $csv_data = $this->process_file($file);
            if ($csv_data === false) throw new Exception("Failed to parse CSV.");

            // Step 2: Fetch active users (if needed)
            $users = $this->get_active_users();
            
            // Step 3: Combine
            $combined = $this->combine_data($csv_data['preview'], $users);

            // Step 4: Insert into table
            $ok = $this->insert_rows_to_table($combined, $table, $job_id);
            if (!$ok) {
                // mark job failed
                $this->update_job_status($job_id, 'error', "Insert failed for {$table}");
                return;
            }
            $this->update_job_status($job_id, 'done', "Inserted " . count($combined) . " rows");

            echo "<p style='color:green'>✅ ACCT_subscriber_base file processed successfully.</p>";

        } catch (Exception $e) {
            log_message('error', "ACCT_subscriber_base Error: " . $e->getMessage());
            $this->update_job_status($job_id, 'error', $e->getMessage());
            echo "<p style='color:red'>Error: " . htmlspecialchars($e->getMessage()) . "</p>";
        }
    }



    /**
     * Dynamically create table based on sample row structure.
     */
    private function create_table_from_sample(string $table, array $sample_row): bool
    {
        if (empty($sample_row)) return false;

        try {
            // normalize table name (similar strategy)
            $table = preg_replace('/[^A-Z0-9_]/i', '_', $table);
            $table = substr($table, 0, 60);
            if (preg_match('/^[0-9]/', $table)) $table = 'T_' . $table;

            // if exists, skip
            if ($this->db->table_exists($table)) return true;

            // remove id if present in sample row keys (avoid duplicate id)
            unset($sample_row['id'], $sample_row['ID'], $sample_row['Id']);

            // build fields using normalized names
            $fields = [];
            foreach ($sample_row as $col => $value) {
                $col_norm = $this->normalize_column_name($col);

                // (optional) crude type inference
                $type = 'VARCHAR';
                $constraint = 255;
                if (is_numeric($value) && strpos($value, '.') === false) {
                    $type = 'INT'; $constraint = 11;
                } elseif (is_numeric($value) && strpos($value, '.') !== false) {
                    $type = 'FLOAT'; $constraint = null;
                } elseif (strtotime($value) !== false) {
                    $type = 'DATETIME'; $constraint = null;
                }

                $fieldDef = ['type' => $type, 'null' => TRUE];
                if ($type === 'VARCHAR') $fieldDef['constraint'] = $constraint;

                $fields[$col_norm] = $fieldDef;
            }

            $this->load->dbforge();
            $this->dbforge->add_field('id INT(11) AUTO_INCREMENT PRIMARY KEY');
            $this->dbforge->add_field($fields);

            if ($this->dbforge->create_table($table, TRUE)) {
                log_message('info', "Created table {$table}");
                return true;
            } else {
                $err = $this->db->error();
                log_message('error', "create_table failed for {$table}: " . json_encode($err));
                return false;
            }
        } catch (Throwable $e) {
            log_message('error', "Exception creating table {$table}: " . $e->getMessage() . "\n" . $e->getTraceAsString());
            echo "<p style='color:red'>Exception creating table: " . htmlspecialchars($e->getMessage()) . "</p>";
            return false;
        }
    }




    /**
     * Ensures table exists (should be done earlier), truncates it, then inserts rows in safe batches.
     *
     * @param array $rows Array of associative rows to insert
     * @param string $table Target table name (unescaped)
     * @return bool true on success, false on failure
     */    
    private function insert_rows_to_table(array $rows, string $table, int $job_id): bool
    {
        if (empty($rows)) {
            echo "<p style='color:orange'>No rows to insert for " . htmlspecialchars($table) . "</p>";
            return true;
        }

        // ensure table exists / created earlier
        if (!$this->db->table_exists($table)) {
            // attempt creation from first row
            if (!$this->create_table_from_sample($table, $rows[0])) {
                echo "<p style='color:red'>Failed to create table {$table}</p>";
                return false;
            }
        }

        // get DB fields (normalized names that exist in table)
        $db_fields = $this->db->list_fields($table);
        $db_fields_map = array_flip($db_fields); // for quick exists check

        // prepare sanitized rows that match DB columns
        $prepared = [];
        $unknown_cols = [];
        foreach ($rows as $r) {
            $new = [];
            foreach ($r as $rawKey => $val) {
                $col = $this->normalize_column_name($rawKey);
                if (isset($db_fields_map[$col])) {
                    $new[$col] = $val === '' ? null : $val;
                } else {
                    $unknown_cols[$col] = true;
                }
            }
            // keep only columns that actual table accepts
            if (!empty($new)) $prepared[] = $new;
        }

        if (empty($prepared)) {
            log_message('error', "No valid columns found to insert into {$table}. Unknown columns: " . implode(',', array_keys($unknown_cols)));
            echo "<p style='color:red'>No valid columns to insert for {$table}</p>";
            return false;
        }

        // optional: log unknown columns for debugging
        if (!empty($unknown_cols)) {
            log_message('error', "Unknown columns ignored when inserting into {$table}: " . implode(',', array_keys($unknown_cols)));
        }

        // now insert with transaction (commit/rollback)
        $this->db->trans_begin();

        $batch_size = 500;
        $inserted = 0;
        foreach (array_chunk($prepared, $batch_size) as $batch) {
            $ok = $this->db->insert_batch($table, $batch);
            if ($ok === false || empty($ok)) {
                // log detailed info
                $err = $this->db->error();
                log_message('error', "insert_batch failed for {$table}. DB Error: " . json_encode($err));
                log_message('error', "Last query: " . $this->db->last_query());
                $this->db->trans_rollback();
                echo "<p style='color:red'>Insert failed. See logs for details.</p>";
                return false;
            }
            $inserted += count($batch);
        }

        if ($this->db->trans_status() === FALSE) {
            $this->db->trans_rollback();
            log_message('error', "Transaction failed when inserting into {$table}");
            return false;
        }

        $this->db->trans_commit();
     
        if (isset($job_id)) {
            $this->update_rows_status($job_id, [
                'table_name'    => $table,
                'total_rows'    => count($prepared),
                'inserted_rows' => $inserted,
                'status'        => 'done'
            ]);
        }

        echo "<p style='color:green'>Inserted {$inserted} rows into " . htmlspecialchars($table) . "</p>";
        log_message('info', "Inserted {$inserted} rows into {$table}");
        return true;
    }



    private function get_table_for_file($filename)
    {
        $map = $this->config->item('file_table_map') ?? [];
        foreach ($map as $pattern => $table) {
            if (stripos($filename, $pattern) !== false) {
                return $table;
            }
        }

        log_message('error', "No matching table found for file: $filename");
        return null;
    }

        /**
     * ✅ Update job progress or metadata (centralized method)
     */
    private function update_rows_status(int $job_id, array $data): void
    {
        try {
            $data['updated_at'] = date('Y-m-d H:i:s');

            $this->db->where('col', $col_value);
            $this->db->update('table', $data);

            log_message('info', "Job {$col_value} updated: " . json_encode($data));
        } catch (Exception $e) {
            log_message('error', "Failed to update job {$col_value}: " . $e->getMessage());
        }
    }


    
    private function update_job_status($job_id, $status, $message = null)
    {
        $this->db->where('id', $job_id);
        $this->db->update('table', [
            'status' => $status,// Update status: 'processing', 'done', 'failed', 'error'
            'end_time' => date('Y-m-d H:i:s'),
            'error_message' => $message
        ]);
    }


    /**
     * Fetch active users from DB
        */
    private function get_active_users() {
        $sql = "
            SELECT 
               
            FROM 
            WHERE 
        ";

        $query = $this->db->query($sql);

        echo "<pre>";
        echo "✅ Database: " . htmlspecialchars($this->db->database) . "\n";
        echo "✅ Query: " . htmlspecialchars($this->db->last_query()) . "\n";
        echo "✅ Rows fetched: " . $query->num_rows() . "\n";
        echo "</pre>";

        return $query->result_array();
    }   

    /**
     * Combine CSV rows with DB users by matching:
     *   CSV.HANDLER_ID_CON ↔ DB.seller_sales_id
     *
     * @param array $csv_rows  Parsed CSV data
     * @param array $db_users  Active users from database
     * @return array Combined rows (ready for DB insert)
     */
    private function combine_data(array $csv_rows, array $db_users): array
    {
        $combined = [];

        // ✅ Index DB users by seller_sales_id (uppercased and trimmed)
        $db_index = [];
        foreach ($db_users as $user) {
            if (!empty($user['seller_sales_id'])) {
                $key = strtoupper(trim(preg_replace('/\s+/', '', (string)$user['seller_sales_id'])));
                $db_index[$key] = $user;
            }
        }

        // ✅ Get DB column names for fallback (empty fields)
        $db_cols = !empty($db_users) ? array_keys($db_users[0]) : [];

        // ✅ Match each CSV row with DB user
        foreach ($csv_rows as $row) {
            $csv_id = isset($row['HANDLER_ID_CON'])
                ? strtoupper(trim(preg_replace('/\s+/', '', (string)$row['HANDLER_ID_CON'])))
                : null;

            if ($csv_id && isset($db_index[$csv_id])) {
                // ✅ Merge CSV + matched DB row
                $combined[] = array_merge($row, $db_index[$csv_id]);
            } else {
                // ⚠️ No match — fill DB fields as empty
                $empty_db = array_fill_keys($db_cols, '');
                $combined[] = array_merge($row, $empty_db);
            }
        }

        return $combined;
    }


    /**
     * Safe header+row combine (handles mismatch).
     */
    private function safe_combine(array $header, array $row) {
        $assoc = [];
        $len = min(count($header), count($row));
        for ($i = 0; $i < $len; $i++) {
            $assoc[$header[$i]] = $row[$i];
        }
        for ($i = $len; $i < count($header); $i++) {
            $assoc[$header[$i]] = null;
        }
        return $assoc;
    }

    /**
     * Reads and parses a CSV file safely.
     * 
     * - Validates file existence and readability.
     * - Extracts header row and normalizes column names.
     * - Reads all data rows and combines them with headers.
     * - Returns structured information about the file.
     *
     * @param string $file  Absolute path to CSV file
     * @return array|false  Returns structured data or false on error
     */
    private function process_file($file)
    {
        // 1️⃣ Validate file accessibility
        if (!file_exists($file) || !is_readable($file)) {
            log_message('error', "File not readable: {$file}");
            echo "<p style='color:red'>File not readable: " . htmlspecialchars($file) . "</p>";
            return false;
        }

        // 2️⃣ Open file for reading
        $handle = fopen($file, 'r');
        if ($handle === false) {
            log_message('error', "Cannot open file: {$file}");
            echo "<p style='color:red'>Cannot open file: " . htmlspecialchars($file) . "</p>";
            return false;
        }

        // 3️⃣ Read delimiter from config
        $delimiter = $this->config->item('delimiter') ?? '|';

        // 4️⃣ Read and normalize header
        $raw_header = fgetcsv($handle, 0, $delimiter);
        if ($raw_header === false) {
            echo "<p style='color:red'>Invalid or empty CSV: " . htmlspecialchars(basename($file)) . "</p>";
            fclose($handle);
            return false;
        }

        $header = array_map(fn($h) => $this->normalize_column_name($h), $raw_header);

        // 5️⃣ Read data rows
        $preview_rows = [];
        $total_rows = 0;

        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            // skip empty lines
            if (empty(array_filter($row, fn($v) => trim($v) !== ''))) continue;

            if (count($row) !== count($header)) {
                log_message('error', "Column mismatch at row {$total_rows} in file {$file}");
            }

            $total_rows++;
            $preview_rows[] = $this->safe_combine($header, $row);
        }

        fclose($handle);

        // 6️⃣ Return structured summary
        return [
            'file'       => $file,
            'header'     => $header,
            'preview'    => $preview_rows,
            'total_rows' => $total_rows
        ];
    }


     /**
     * Find the oldest CSV file in the folder (returns full path or false).
     */
    private function get_oldest_file() {
        $path = rtrim($this->data_path, '/\\') . DIRECTORY_SEPARATOR;

        if (!is_dir($path)) {
            echo "<p style='color:red'>Error: data_path does not exist: " . htmlspecialchars($path) . "</p>";
            return false;
        }

        $files = glob($path . '*.csv');
        if (!$files) return false;

        usort($files, function($a, $b) {
            return filemtime($a) - filemtime($b);
        });

        return $files[0];
    }

    //************************************************************ */

    private function start_new_job($file)
    {
        $data = [
            'file_name' => basename($file),
            'file_path' => $file,
            'status' => 'processing',
            'start_time' => date('Y-m-d H:i:s')
        ];

        if (!$this->db->insert('table', $data)) {
            log_message('error', 'Failed to insert table for: ' . $file);
            return false;
        }

        return $this->db->insert_id();
    }

    /**
     * Normalize a CSV header / column name into a safe SQL identifier.
     */
    private function normalize_column_name(string $col): string
    {
        // trim + uppercase (your choice; keep consistent with creation)
        $col = trim((string)$col);
        $col = strtoupper($col);

        // Replace invalid chars with underscore
        $col = preg_replace('/[^A-Z0-9_]/', '_', $col);

        // truncate to 60 chars (MySQL limit ~64)
        $col = substr($col, 0, 60);

        // avoid starting with digit:
        if (preg_match('/^[0-9]/', $col)) {
            $col = 'C_' . $col;
        }

        // ensure not empty
        if ($col === '') {
            $col = 'C_EMPTY';
        }

        return $col;
    }



    // ... helper methods ends here ...
}
