<?php

/**
 * -------------------------------------------------------------------------
 * UsedItemsExport plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of UsedItemsExport.
 *
 * UsedItemsExport is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * UsedItemsExport is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with UsedItemsExport. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @author    François Legastelois
 * @copyright Copyright (C) 2016-2022 by UsedItemsExport plugin team.
 * @license   AGPLv3 https://www.gnu.org/licenses/agpl-3.0.html
 * @link      https://github.com/pluginsGLPI/useditemsexport
 * -------------------------------------------------------------------------
 */
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Asset\AssetDefinitionManager;
use Safe\DateTime;

use function Safe\file_get_contents;
use function Safe\file_put_contents;

class PluginUseditemsexportCertificate extends CommonDBTM
{
    public static $rightname = 'plugin_useditemsexport_export';

    public static function getTypeName($nb = 0)
    {
        return __s('Certificate generator', 'useditemsexport');
    }
    /**
     * @see CommonGLPI::getTabNameForItem()
    **/
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof User || $item instanceof Computer) {
            $nb = 0;
            if ($_SESSION['glpishow_count_on_tabs']) {
                $nb = self::countForItem($item);
            }
            if (Session::haveRightsOr('plugin_useditemsexport_export', [READ, CREATE, PURGE])) {
                return self::createTabEntry(self::getTypeName(), $nb, $item::getType(), PluginUseditemsexportConfig::getIcon());
            }
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (($item instanceof User || $item instanceof Computer) && Session::haveRightsOr('plugin_useditemsexport_export', [READ, CREATE, PURGE])) {
            $PluginUseditemsexportCertificate = new self();
            $PluginUseditemsexportCertificate->showForUser($item);
        }

        return true;
    }

    /**
     * @param $item    CommonDBTM object
    **/
    public static function countForItem(CommonDBTM $item)
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = getTableForItemType(self::class);
        if (!$DB->tableExists($table)) {
            return 0;
        }

        if ($item instanceof Computer) {
            $users_id = $item->getField('users_id');
            return $users_id ? countElementsInTable($table, ['users_id' => $users_id]) : 0;
        }

        return countElementsInTable($table, ['users_id' => $item->getID()]);
    }

    /**
     * Get all generated export for user.
     *
     * @param $users_id user ID
     *
     * @return array of exports
    **/
    public static function getAllForUser($users_id)
    {
        /** @var DBmysql $DB */
        global $DB;

        $exports = [];
        $table = getTableForItemType(self::class);

        if (!$DB->tableExists($table)) {
            return $exports;
        }

        // Get default one
        $it = $DB->request([
            'FROM'  => $table,
            'WHERE' => ['users_id' => $users_id],
        ]);
        foreach ($it as $data) {
            $exports[$data['id']] = $data;
        }

        return $exports;
    }

    /**
     * @param CommonDBTM $item
     * @param array $options
     * @return void
     */
    public function showForUser($item, $options = [])
    {
        /**
         * @var array $CFG_GLPI
         */
        global $CFG_GLPI;
        global $DB;

        $is_computer = $item instanceof Computer;
        $computer_id = $is_computer ? $item->getField('id') : 0;
        $users_id = $is_computer ? $item->getField('users_id') : $item->getField('id');

        $exports = self::getAllForUser($users_id);
        $rand    = mt_rand();

        $canpurge  = self::canPurge();
        $cancreate = self::canCreate();

        $validity[]= "Permanente";
        $validity[]= "Temporal";

        // Se añaden los identificadores de tickets los cuales están abiertos.
        $query_ticket_ids = "SELECT DISTINCT t.id 
                     FROM `glpi_tickets` t
                     INNER JOIN `glpi_tickets_users` tu ON t.id = tu.tickets_id
                     WHERE t.status = 2 
                     AND tu.users_id = " . intval($users_id) . " AND tu.type = 1
                     ORDER BY t.id DESC";
        $result_ticket_ids= $DB->doQuery($query_ticket_ids);

        $ticket_ids = [];
        $ticket_ids[]= "----";

        while ($row = $DB->fetchAssoc($result_ticket_ids)) {
            $ticket_ids[$row['id']] = $row['id'];
        }

        if ($cancreate) {
            TemplateRenderer::getInstance()->display(
                '@useditemsexport/certificate.html.twig',
                [
                    'action'      => $CFG_GLPI['root_doc'] . '/plugins/useditemsexport/front/certificate.form.php',
                    'computer_id' => $computer_id,
                    'users_id'    => $users_id,
                    'ticket_ids'  => $ticket_ids,
                    'validity'    => $validity,
                    'use_reasons' => $use_reasons,
                ],
            );
        }

        $entries = [];
        foreach ($exports as $row) {

            $user = new User();
            $user->getFromDB($row['authors_id']);

            $doc = new Document();
            $doc->getFromDB($row['documents_id']);

            $entries[] = [
                'itemtype' => self::class,
                'id' => $row['id'],
                'ref' => $row['refnumber'],
                'date_mod' => Html::convDateTime($row['date_mod']),
                'users_id' => $user->getLink(),
                'doc' =>  $doc->getDownloadLink(),
            ];
        }

        TemplateRenderer::getInstance()->display('components/datatable.html.twig', [
            'is_tab' => true,
            'nofilter' => true,
            'columns' => [
                'ref' => __s('Reference number of export', 'useditemsexport'),
                'date_mod' => __s('Date of export', 'useditemsexport'),
                'users_id' => __s('Author of export', 'useditemsexport'),
                'doc' => __s('Export document', 'useditemsexport'),
            ],
            'formatters' => [
                'ref' => 'raw_html',
                'date_mod' => 'raw_html',
                'users_id' => 'raw_html',
                'doc' => 'raw_html',
            ],
            'entries' => $entries,
            'total_number' => count($entries),
            'filtered_number' => count($entries),
            'showmassiveactions' => $cancreate || $canpurge,
            'massiveactionparams' => [
                'num_displayed' => min($_SESSION['glpilist_limit'], count($entries)),
                'container'     => 'mass' . static::class . $rand,
            ],
        ]);
    }

    /**
     * Generate PDF for computer and add entry into DB
     *
     * @param $computer_id computer ID
     *
     * @return boolean
    **/
    public static function generatePDF($computer_id)
    {
        global $DB;

        self::ensureTableExists();
        $num       = self::getNextNum();
        $refnumber = self::getNextRefnumber();

        if (!isset($_SESSION['plugins']['useditemsexport']['config'])) {
            PluginUseditemsexportConfig::loadInSession();
        }
        $useditemsexport_config = $_SESSION['plugins']['useditemsexport']['config'];

        $validity = $_POST['validity'] ?? null;
        $ticket_id = $_POST['ticket_id'] ?? null;
        $useby_date_string = $_POST['useby_date'] ?? null;
        $use_reasons = $_POST['use_reasons_text'] ?? null;
        $use_reasons_350 = $use_reasons !== null 
            ? substr($use_reasons, 0, 350) 
            : null;

        if($ticket_id == 0){
            Session::addMessageAfterRedirect(
                __('Es obligatorio especificar el nº de ticket al que va asociado el certificado.'),
                false,
                ERROR
            );

            Html::back();
            return false;
        }

        $document_tag_id= -1;

        // Se obtiene el ID de la categoría de documento de solicitante a asignar al primer trigger de asignación de documento.
        if($DB->tableExists("glpi_plugin_documenso_bridgeconfigs")){
            $query_config= "SELECT * FROM `glpi_plugin_documenso_bridgeconfigs` WHERE id = 1";
            $result_config= $DB->doQuery($query_config);
            $configs = $DB->fetchAssoc($result_config);
            $req_cat_name= $configs["category_name_requester"];

            $query_id_req= "SELECT * FROM `glpi_documentcategories` WHERE name = '".$req_cat_name."'";
            $result_id_req= $DB->doQuery($query_id_req);
            $requester = $DB->fetchAssoc($result_id_req);

            $document_tag_id= $requester["id"];
        }

        if($document_tag_id == -1){
            Session::addMessageAfterRedirect(
                __('Para realizar el proceso de firma automática, se debe de tener instalado en el sistema el plugin "DocumensoBridge".'),
                false,
                ERROR
            );
            
            $document_tag_id= 0;
        }

        $ticket = new Ticket();
        $ticket->getFromDB($ticket_id);

        // Entidad en la que se trabaja actualmente
        $entity = new Entity();
        $entity->getFromDB($_SESSION['glpiactive_entity']);
        $entity_address = '<h3>' . $entity->fields['name'] . '</h3><br />';
        $entity_address .= $entity->fields['address'] . '<br />';
        $entity_address .= $entity->fields['postcode'] . ' - ' . $entity->fields['town'] . '<br />';
        $entity_address .= $entity->fields['country'] . '<br />';
        if (isset($entity->fields['email'])) {
            $entity_address .= __s('Email') . ' : ' . $entity->fields['email'] . '<br />';
        }
        if (isset($entity->fields['phonenumber'])) {
            $entity_address .= __s('Phone') . ' : ' . $entity->fields['phonenumber'] . '<br />';
        }

        // Si se indica como un certificado TEMPORAL, pero NO se especifica la fecha, devuelve error.
        if($validity == 1 && $useby_date_string == ""){
            Session::addMessageAfterRedirect(
                __('Es obligatorio especificar la fecha del límite de uso cuando se indique el certificado como temporal.'),
                false,
                ERROR
            );

            Html::back();
            return false;
        }

        $useby_date = new DateTime($useby_date_string);
        $useby_date_parsed = $useby_date->format('d/m/Y');

        $Computer = new Computer();
        $Computer->getFromDB($computer_id);
        $users_id= $Computer->fields['users_id'];

        $User = new User();
        $User->getFromDB($users_id);
        $user_nick= $User->fields['name'];

        $state_id= 0;
        $exceded_rows= 0;

        $lines_count= 0;
        $total_count= 0;
        $cert_names = [];

        $friendly_name_user= self::formatearNombre($User->fields['realname']) . ', ' . self::formatearNombre($User->fields['firstname']);

        $generation_date= new DateTime();
        $generation_date_parsed= $generation_date->format('d/m/Y');

        $serial_number= $Computer->fields['serial'];

        $observer_id= -1;

        // Se obtienen los detalles del observer para implementarlo en el certificado
        if($DB->tableExists("glpi_tickets_users")){
            $query_ticket_users= "SELECT * FROM glpi_tickets_users WHERE tickets_id = '".$ticket_id."';";
            $result= $DB->doQuery($query_ticket_users);
            while ($row = $DB->fetchAssoc($result)) {
                // REQUESTER    
                if($row["type"] == 3){
                    $observer_id= $row["users_id"];
                }
            }
        }

        if($observer_id == -1){
            Session::addMessageAfterRedirect(
                __('Debe de existir un observador asociado al ticket para asignarlo como autorizador del certificado.'),
                false,
                ERROR
            );

            Html::back();
            return false;
        }

        $certificates = [];

        $Author = new User();
        $Author->getFromDB($observer_id);
        $friendly_name_author= self::formatearNombre($Author->fields['realname']) . ', ' . self::formatearNombre($Author->fields['firstname']);
        $author_nick= $Author->fields['name'];

        // OBTENER LOS DISTINTOS CERTIFICADOS
        $query_cert= "SELECT * FROM `glpi_certificates_items` WHERE items_id = '".$computer_id."' AND itemtype= 'Computer' ORDER BY `date_creation` DESC";
        $result_cert= $DB->doQuery($query_cert);
        
        // PROCESAR CADA CERTIFICADO
        while($certificate = $DB->fetchAssoc($result_cert)){
            
            if($total_count === 0){
                $initial_date = new DateTime($certificate['date_creation']);
                $filter_date = $initial_date->format('Y-m-d');
            }

            else if($total_count >= 5){
                break;
            }
                
            $certificate_id = $certificate['certificates_id'];
            $Certificate = new Certificate();
            $Certificate->getFromDB($certificate_id);

            $certificate_name_parsed = self::nombreCertificado($Certificate->fields['name']);
            $representative_name = self::representanteCertificado($Certificate->fields['name']);

            $certification_date = new DateTime($certificate['date_creation']);

            // NO incluye los certificados que se encuentren en una fecha distinta a la del certificado más reciente
            if($certification_date->format('Y-m-d') != $filter_date){
                break;
            }

            $total_count++;
            $certificates[] = [
                'id'              => $certificate_id,
                'name'            => $certificate_name_parsed,
                'representative'  => $representative_name,
            ];
        
        }

        if ($certificates === []) {
            Session::addMessageAfterRedirect(
                __('El material debe de tener al menos un certificado asignado.'),
                false,
                ERROR
            );

            Html::back();
            return false;
        }

        $content = TemplateRenderer::getInstance()->render(
            '@useditemsexport/certificate_template.html.twig',
            [
                'entity_address'   => $entity_address,
                'refnumber'        => $refnumber,
                'author_name'      => $friendly_name_author,
                'certificates'     => $certificates,
                'author_nick'      => $author_nick,
                'user_name'        => $friendly_name_user,
                'user_nick'        => $user_nick,
                'generationdate'   => $generation_date_parsed,
                'ticket_id'        => $ticket_id,
                'serial_number'    => $serial_number,
                'validity'         => $validity,
                'useby_date'       => $useby_date_parsed,
                'certificate_name' => $certificate_name_parsed,
                'total_count'      => $total_count,
                'use_reasons'      => $use_reasons_350
            ],
        );


        // Se genera el PDF
        $pdf = new GLPIPDF([
            'orientation' => $useditemsexport_config['orientation'],
            'format'      => $useditemsexport_config['format'],
        ]);
        $pdf->setTotalCount($total_count);
        $pdf->WriteHTML($content);
        $contentPDF = $pdf->Output('', 'S');

        $firstname = $User->fields['firstname'];
        $realname  = $User->fields['realname'];

        $nombre_completo = trim($firstname . ' ' . $realname);

        $prefix= '#' . $ticket_id . '_';
        
        if($ticket_id === ""){
            $prefix= '';
        }

        $filename= $prefix . $serial_number;

        // NOMBRE DE ARCHIVO PDF
        file_put_contents(GLPI_UPLOAD_DIR . '/' . $filename . '.pdf', $contentPDF);
        $documents_id = self::createDocument($filename, $document_tag_id);

        $export = new self();
        $export->add([
            'users_id'     => $users_id,
            'date_mod'     => date('Y-m-d H:i:s'),
            'num'          => $num,
            'refnumber'    => $refnumber,
            'authors_id'   => Session::getLoginUserID(),
            'documents_id' => $documents_id,
        ]);

        $cert_count= 0;

        // SE ASOCIA EL DOCUMENTO CON LOS CERTIFICADOS QUE SE INCLUYEN EN EL PDF
        foreach($certificates as $certificate){
            // Elimina la categoría del documento para que en futuras asignaciones NO active el plugin de DocumensoBridge.
            if($cert_count == 1){
                self::editDocumentCategory($documents_id);
            }

            $cert_id = $certificate['id'];
            $doc_item = new Document_Item();
            $doc_item->add([
                'documents_id' => $documents_id,     // El ID del documento
                'itemtype'     => 'Certificate',     // Tipo de objeto al que se vincula
                'items_id'     => $cert_id,          // El ID del certificado (tu "id")
            ]);
            $cert_count++;
        }

        return true;
    }

    /**
     * Change the format of the name to be more readable (capitalize first letter of each word, except for prepositions)
     * @param string $texto Name or surname to format.
     * @return string the formatted name or surname.
     */
    public static function formatearNombre($texto){
        $preposiciones = ['de', 'del', 'la', 'las', 'los', 'y'];

        $palabras = preg_split('/\s+/', mb_strtolower(trim($texto), 'UTF-8'));

        foreach ($palabras as $i => $palabra) {

            // Si es una preposición
            if (in_array($palabra, $preposiciones, true)) {

                // Primera palabra de una secuencia de preposiciones
                if ($i > 0 && in_array($palabra, $preposiciones, true)) {
                    // Preposición que NO es la primera palabra
                    $palabras[$i] = $palabra;
                } else {
                    $palabras[$i] = mb_convert_case($palabra, MB_CASE_TITLE, 'UTF-8');
                }
                continue;
            }

            // Palabra normal
            $palabras[$i] = mb_convert_case($palabra, MB_CASE_TITLE, 'UTF-8');
        }

        return implode(' ', $palabras);
    }

    /**
     * Retrieves the name of the certificate without the last word
     * @param string $certificate_name
     * @return string Formatted name of the certificate
     */
    public static function nombreCertificado(string $certificate_name): string
    {
        return preg_replace('/\s+\S+\s*$/u', '', trim($certificate_name));
    }

    /**
     * Retrieves the name of the representative of the certificate
     * @param string $certificate_name
     * @return string representative name of the certificate
     */
    public static function representanteCertificado(string $certificate_name): string
    {
        $cadena = trim($certificate_name);
        $pos = strrpos($cadena, ' ');

        return $pos === false ? $cadena : substr($cadena, $pos + 1);
    }


    /**
     * Store Document into GLPi DB
     * @param string $refnumber
     * @param integer $document_category_id Category Document identifier.
     * @return integer id of Document
     */
    public static function createDocument($refnumber, $document_category_id = 0)
    {
        $doc = new Document();

        $input                          = [];
        $input['entities_id']           = $_SESSION['glpiactive_entity'];
        $input['name']                  = __s('Used-Items-Export', 'useditemsexport') . '-' . $refnumber;
        $input['upload_file']           = $refnumber . '.pdf';
        $input['documentcategories_id'] = $document_category_id;
        $input['mime']                  = 'application/pdf';
        $input['date_mod']              = date('Y-m-d H:i:s');
        $input['users_id']              = Session::getLoginUserID();

        $doc->check(-1, CREATE, $input);
        $newdocid = $doc->add($input);

        return $newdocid;
    }

    /**
     * Reset the Document Category of a Document
     * @param integer $document_id Document identifier.
     * @param integer $document_category_id Category Document identifier.
     * @return integer id of Document
     */
    public static function editDocumentCategory($document_id, $document_category_id = 0)
    {
        $doc = new Document();

        if ($doc->getFromDB($document_id)) {
            $doc->update([
                'id' => $document_id,
                'documentcategories_id' => $document_category_id
            ]);
        }
    }

    /**
     * Get next num
     * @return integer
     */
    public static function getNextNum()
    {
        /** @var DBmysql $DB */
        global $DB;

        $result = $DB->request([
            'SELECT' => [new QueryExpression('MAX(' . $DB::quoteName('num') . ') AS ' . $DB::quoteName('num'))],
            'FROM'   => self::getTable(),
        ]);
        $nextNum = count($result) > 0 ? $result->current()['num'] : false;
        if (!$nextNum) {
            return 1;
        } else {
            $nextNum++;

            return $nextNum;
        }
    }

    /**
     * Compute next refnumber
     * @return string
     */
    public static function getNextRefnumber()
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($nextNum = self::getNextNum()) {
            $nextRefnumber = str_pad((string) $nextNum, 4, '0', STR_PAD_LEFT);
            $date          = new DateTime();

            return $nextRefnumber . '-' . $date->format('Y');
        } else {
            return '';
        }
    }

    public static function ensureTableExists()
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = getTableForItemType(self::class);
        if ($DB->tableExists($table)) {
            return true;
        }

        $default_charset   = DBConnection::getDefaultCharset();
        $default_collation = DBConnection::getDefaultCollation();
        $default_key_sign  = DBConnection::getDefaultPrimaryKeySignOption();

        $query = "CREATE TABLE IF NOT EXISTS `$table` (
              `id` INT {$default_key_sign} NOT NULL AUTO_INCREMENT,
              `users_id` INT {$default_key_sign} NOT NULL DEFAULT '0',
              `date_mod` TIMESTAMP NULL DEFAULT NULL,
              `num` SMALLINT NOT NULL DEFAULT 0,
              `refnumber` VARCHAR(9) NOT NULL DEFAULT '0000-0000',
              `authors_id` INT {$default_key_sign} NOT NULL DEFAULT '0',
              `documents_id` INT {$default_key_sign} NOT NULL DEFAULT '0',
           PRIMARY KEY  (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
        $DB->doQuery($query);

        return true;
    }

    /**
     * Install all necessary tables for the plugin
     *
     * @return boolean True if success
     */
    public static function install(Migration $migration)
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = getTableForItemType(self::class);

        if (!$DB->tableExists($table)) {
            $migration->displayMessage("Installing $table");
            self::ensureTableExists();
        }

        return true;
    }

    /**
     * Uninstall previously installed tables of the plugin
     *
     * @return void
     */
    public static function uninstall()
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = getTableForItemType(self::class);
        $query = 'DROP TABLE IF EXISTS `' . $table . '`';
        $DB->doQuery($query);
    }

    /**
     * Clean GLPi DB on export purge
     *
     * @return void
     */
    public function cleanDBonPurge()
    {
        // Clean Document GLPi
        $doc = new Document();
        $doc->getFromDB($this->fields['documents_id']);
        $doc->delete(['id' => $this->fields['documents_id']], true);
    }
}
