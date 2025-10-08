

<?php
defined('BASEPATH') OR exit('No direct script access allowed');

// ✅ Use double backslashes for Windows paths OR single forward slashes (recommended)

//Live
$config['upload_folder_path'] = '';
$config['upload_folder_path'] = '';

// Optional future paths (you can uncomment later)
//Staging
//http://localhost/
// $config['upload_folder_path'] = '';

// $config['processed_folder_path'] = '';


// ✅ File settings
$config['file_extension'] = 'csv'; // or 'txt' if pipe-separated
$config['delimiter'] = '|';



//Staging
$config['file_table_map'] = [
    'table'  => '',   // 
    'table' => '',   // e.g. 
    'table'  => '',   // e.g. 
    'table'  => '',   // e.g. 
    'table'  => '',   // e.g. 
    'table' => '',   // e.g. 
    'table'  => '',   // e.g. 
    'table'  => '',   // e.g. 
];
