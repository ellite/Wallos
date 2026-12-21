<?php
/*
Parameters:
- api_key: the API key of the user (required). Send it by POST to keep it out of access logs.
- images: 0 to leave the images out, for clients that only refresh their copy. Records
  still name their files, served from images/uploads/logos/. Such a document cannot
  restore logos, so do not keep it as a backup.

Returns: success, title and data, the account's records and logos in the format
described in includes/user_data_transfer.php. Save "data" as is to import it later.
*/

require_once '../../includes/connect_endpoint.php';
require_once '../../includes/api_helpers.php';
require_once '../../includes/user_data_transfer.php';

header('Content-Type: application/json; charset=UTF-8');

$userId = wallos_api_user_id($db, $_REQUEST);

$embedImages = ($_REQUEST['images'] ?? '1') !== '0';

wallos_api_respond(true, 'data', ['data' => wallos_export_user_data($db, $userId, '../../images/uploads/logos/', $embedImages)]);
