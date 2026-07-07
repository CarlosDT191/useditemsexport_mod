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

class PluginUseditemsexportExport extends CommonDBTM
{
    public static $rightname = 'plugin_useditemsexport_export';

    public static function getTypeName($nb = 0)
    {
        return __s('Used items export', 'useditemsexport');
    }
    /**
     * @see CommonGLPI::getTabNameForItem()
    **/
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof User) {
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
        if ($item instanceof User && Session::haveRightsOr('plugin_useditemsexport_export', [READ, CREATE, PURGE])) {
            $PluginUseditemsexportExport = new self();
            $PluginUseditemsexportExport->showForUser($item);
        }

        return true;
    }

    /**
     * @param $item    CommonDBTM object
    **/
    public static function countForItem(CommonDBTM $item)
    {
        return countElementsInTable(getTableForItemType(self::class), ['users_id' => $item->getID()]);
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

        // Get default one
        $it = $DB->request([
            'FROM'  => getTableForItemType(self::class),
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

        $users_id = $item->getField('id');

        $exports = self::getAllForUser($users_id);
        $rand    = mt_rand();

        $canpurge  = self::canPurge();
        $cancreate = self::canCreate();

        // Se añaden los identificadores de tickets los cuales están abiertos.
        $query_ticket_ids = "SELECT DISTINCT t.id 
                     FROM `glpi_tickets` t
                     INNER JOIN `glpi_tickets_users` tu ON t.id = tu.tickets_id
                     WHERE t.status = 2 
                     AND tu.users_id = " . intval($users_id) . " AND tu.type != 2
                     ORDER BY t.id DESC";
        $result_ticket_ids= $DB->doQuery($query_ticket_ids);

        $ticket_ids = [];
        $ticket_ids[]= "----";

        while ($row = $DB->fetchAssoc($result_ticket_ids)) {
            $ticket_ids[$row['id']] = $row['id'];
        }

        $devolution[]= "Asignación de material";
        $devolution[]= "Devolución de material";

        if ($cancreate) {
            TemplateRenderer::getInstance()->display(
                '@useditemsexport/export.html.twig',
                [
                    'action'      => $CFG_GLPI['root_doc'] . '/plugins/useditemsexport/front/export.form.php',
                    'users_id'    => $users_id,
                    'ticket_ids'  => $ticket_ids,
                    'devolution'  => $devolution,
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
     * Generate PDF for user and add entry into DB
     *
     * @param $users_id user ID
     *
     * @return boolean
    **/
    public static function generatePDF($users_id)
    {
        global $DB;

        $num       = self::getNextNum();
        $refnumber = self::getNextRefnumber();

        if (!isset($_SESSION['plugins']['useditemsexport']['config'])) {
            PluginUseditemsexportConfig::loadInSession();
        }
        $useditemsexport_config = $_SESSION['plugins']['useditemsexport']['config'];

        $ticket_id  = $_POST['ticket_id'] ?? null;
        $devolution = $_POST['devolution'] ?? null;
        $filter = $_POST['filter_date'] ?? null;
        $observations = $_POST['observations_text'] ?? null;
        $observations_512 = $observations !== null 
            ? substr($observations, 0, 512) 
            : null;

        if($ticket_id == 0){
            $ticket_id= "";
        }

        if($filter !== "" && $filter !== null){
            $filter_date = DateTime::createFromFormat('Y-m-d', $filter);
        }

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

        $category_id= 0;

        // Se recogen las categorías de requester y observer
        if($DB->tableExists("glpi_plugin_documenso_bridgeconfigs") && $ticket_id !== ""){
            $query_config= "SELECT * FROM `glpi_plugin_documenso_bridgeconfigs` WHERE id = 1";
            $result_config= $DB->doQuery($query_config);
            $configs = $DB->fetchAssoc($result_config);
            $req_cat_name= $configs["category_name_requester"];
            $obs_cat_name= $configs["category_name_observer"];

            $query_id_req= "SELECT * FROM `glpi_documentcategories` WHERE name = '".$req_cat_name."'";
            $result_id_req= $DB->doQuery($query_id_req);
            $requester = $DB->fetchAssoc($result_id_req);

            $query_id_obs= "SELECT * FROM `glpi_documentcategories` WHERE name = '".$obs_cat_name."'";
            $result_id_obs= $DB->doQuery($query_id_obs);
            $observer = $DB->fetchAssoc($result_id_obs);
        }

        $User = new User();
        $User->getFromDB($users_id);
        $Author = new User();
        $Author->getFromDB(Session::getLoginUserID());

        $items_for_twig = [];
        $allUsedItemsForUser = self::getAllUsedItemsForUser($users_id);
        $total_count = 0;
        $title_doc= "";
        $date_title= "";

        $state_id= 0;
        $exceded_rows= 0;

        // Se recoge el id del estado "Asignado"
        if(!$devolution){
            $query_state= "SELECT * FROM `glpi_states` 
                            WHERE name = 'Asignado'";
            $result_state= $DB->doQuery($query_state);
            $state = $DB->fetchAssoc($result_state);
            $state_id = $state['id'];
            $title_doc= "ASIGNACIÓN DE MATERIAL";
            $date_title= __('Assignation date', 'useditemsexport');
        }

        // Se recoge el id del estado "Libre"
        else{
            $query_state= "SELECT * FROM `glpi_states` 
                            WHERE name = 'Libre'";
            $result_state= $DB->doQuery($query_state);
            $state = $DB->fetchAssoc($result_state);
            $state_id = $state['id'];
            $title_doc= "DEVOLUCIÓN DE MATERIAL";
            $date_title= __('Devolution date', 'useditemsexport');
        }

        $lines_count= 0;

        $friendly_name_user= self::formatearNombre($User->fields['realname']) . ', ' . self::formatearNombre($User->fields['firstname']);
        $friendly_name_author= self::formatearNombre($Author->fields['realname']) . ', ' . self::formatearNombre($Author->fields['firstname']);

        $generation_date= new DateTime();
        $generation_date_parsed=  $generation_date->format('d/m/Y');

        // Primer bucle (itera sobre los tipos de materiales: Ordenador, Monitor, ...)
        foreach ($allUsedItemsForUser as $itemtype => $used_items) {
            $item_obj = getItemForItemtype($itemtype);
            // Segundo bucle (itera sobre cada uno de los materiales del tipo concreto asignados al user)
            foreach ($used_items as $item_datas) {
                // Variable que comprueba si hubo un cambio de asignación
                $assigned= true;
                
                $device_model_name= "";
                $manufacturer_name= "";
                
                $Manufacturer = new Manufacturer();
                if ($Manufacturer->getFromDB($item_datas['manufacturers_id'])) {
                    $manufacturer_name = $Manufacturer->fields['name'];
                }           

                $itemtype_lower= strtolower($itemtype);
                // Restringe los utensilios específicos del usuario
                if($itemtype_lower !== "computer" && $itemtype_lower !== "monitor" && $itemtype_lower !== "printer" &&
                   $itemtype_lower !== "networkequipment" && $itemtype_lower !== "peripheral" && $itemtype_lower !== "phone"){
                    
                    continue;
                }

                $model_id_cat= $itemtype_lower . "models_id";
                $model_id= $item_datas[$model_id_cat];
                $table_name= "glpi_" . $itemtype_lower . "models";

                // Se comprueba que exista el modelo y que no ha fallado la consulta a la BD
                if($model_id !== 0){
                    // Se obtiene el modelo del item específico
                    $query= "SELECT * FROM `$table_name` WHERE id = '".$model_id."'";
                    $result= $DB->doQuery($query);
                    $device_model = $DB->fetchAssoc($result);
                    if ($device_model) {
                        $device_model_name = $device_model['name'];
                    }
                }

                // Se obtiene la fecha de asignación accediendo al ÚLTIMO CAMBIO A ASIGNADO / LIBRE
                $query_date= "SELECT * FROM `glpi_logs` 
                                WHERE itemtype = '".$itemtype."' 
                                    AND items_id= '".$item_datas['id']."' 
                                    AND new_id= '".$state_id."'
                                    AND id_search_option= 31
                                ORDER BY date_mod DESC LIMIT 1";
                
                $result_date= $DB->doQuery($query_date);

                // Se comprueba que el material esté ahora mismo Asignado / libre
                if($state_id != $item_datas["states_id"]){
                    continue;
                }

                // Si no se encontró ningún log, significa que se creó con estado Asignado / Libre
                if($DB->numrows($result_date)=== 0){
                    $assigned= false;
                }

                // Si se ejecuta la devolución de material se depuran los resultados correctos
                if($devolution){
                    $query_change_assign_log= "SELECT * FROM `glpi_logs` 
                                        WHERE itemtype = '".$itemtype."' 
                                                AND items_id= '".$item_datas['id']."' 
                                                AND old_value LIKE 'Asignado%'
                                        ORDER BY date_mod DESC LIMIT 1";
                    $result_change_assign_log= $DB->doQuery($query_change_assign_log);
                    
                    // Se comprueba si hubo un cambio de estado de Asignado a otro valor
                    if($DB->numrows($result_change_assign_log) === 0){
                        continue;
                    }
                    
                    $query_reassignation=   "SELECT * FROM `glpi_logs` 
                                            WHERE itemtype = '".$itemtype."' 
                                                    AND items_id= '".$item_datas['id']."' 
                                                    AND id_search_option= 70
                                            ORDER BY date_mod DESC LIMIT 1";
                    $result_reassignation= $DB->doQuery($query_reassignation);

                    // Se comprueba si hubo una reasignación de material previa (cambio de material a otro usuario)
                    if($DB->numrows($result_reassignation) !== 0){
                        $change_assign_log = $DB->fetchAssoc($result_change_assign_log);
                        $result_reassignation = $DB->fetchAssoc($result_reassignation);
                        
                        // Si hubo una reasignación, se comprueba que fue antes del último log de cambio de estado
                        if($change_assign_log["date_mod"] < $result_reassignation["date_mod"]){
                            continue;
                        }
                    }
                }
        
                $date_mod_instance = $DB->fetchAssoc($result_date);
                
                if($date_mod_instance){
                    $date_mod = $date_mod_instance['date_mod'];
                    $assigned_date = new DateTime($date_mod);
                }

                // Si se crea el material ya asignado, se utiliza como fecha de asignación la de creación
                if(!$assigned){

                    // Los materiales creados con estado Libre no se añaden en la devolución 
                    // (ya que es obligatorio que antes estuviese como Asignado)
                    if($devolution){
                        continue;
                    }

                    $assigned_date = new DateTime($item_datas['date_creation']);
                    $assigned_date_parsed = $assigned_date->format('d/m/Y');
                }

                // Filtra por fecha (elimina a los materiales con fechas más antiguas al del filtrado)
                if($filter !== "" && $filter !== null){
                    if($filter_date > $assigned_date){
                        continue;
                    }
                }

                $assigned_date_parsed = $assigned_date->format('d/m/Y');
                
                $manufacturer_count = intdiv(strlen($manufacturer_name), 21);
                $model_count = intdiv(strlen($device_model_name), 30);   
                $serial_number_count= intdiv(strlen($item_datas['serial']), 17);     

                $lines_count+= max($manufacturer_count, $model_count, $serial_number_count) + 1;

                /**********************************************************************************
                        POSIBLE PUNTO CRÍTICO EN CASO DE ERROR DE GENERACIÓN DE DOCUMENTO
                ***********************************************************************************/

                // Motivo principal si ocurre un error de generación de documento: 
                // los campos de firma superan el límite inferior del documento ya sea por cantidad de elementos o por el número de líneas

                // Primer límite de líneas: eliminar comentario.
                if($lines_count >= 18){
                    $observations_512= null;

                    // Segundo límite de líneas: si el nombre es excesivamente largo, no se implementan los últimos elementos
                    if($lines_count == 21 && (strlen($friendly_name_user) >= 37 || strlen($friendly_name_author) >= 37)){
                        $lines_count-= max($manufacturer_count, $model_count, $serial_number_count) + 1;
                        continue;
                    }

                    // Tercer límite de líneas: capar los materiales que se incluyen en el documento.
                    if($lines_count >= 25 || $total_count == 22){
                        $lines_count-= max($manufacturer_count, $model_count, $serial_number_count) + 1;
                        continue;
                    }
                }

                /**********************************************************************************
                                            FINAL PUNTO CRÍTICO
                ***********************************************************************************/

                $items_for_twig[] = [
                    'serial'          => $item_datas['serial'] ?? '',
                    'otherserial'     => $item_datas['otherserial'] ?? '',
                    'name'            => $item_datas['name'],
                    'model'           => $device_model_name,
                    'manufacturer'    => $manufacturer_name,
                    'assignationdate' => $assigned_date_parsed,
                    'type'            => $item_obj->getTypeName(1),
                ];

                // Se añade el material al contador de materiales del documento
                $total_count++;
            }
        }

        $content = TemplateRenderer::getInstance()->render(
            '@useditemsexport/export_template.html.twig',
            [
                'entity_address' => $entity_address,
                'refnumber'      => $refnumber,
                'items'          => $items_for_twig,
                'author_name'    => $friendly_name_author,
                'user_name'      => $friendly_name_user,
                'config'         => $useditemsexport_config,
                'generationdate' => $generation_date_parsed,
                'ticket_id'      => $ticket_id,
                "observations"   => $observations_512,
                'subtitle'       => $title_doc,
                'date_title'     => $date_title,
                'n_bloques'      => $lines_count,
            ],
        );

        $pdf = new GLPIPDF([
            'orientation' => $useditemsexport_config['orientation'],
            'format'      => $useditemsexport_config['format'],
        ]);
        $pdf->WriteHTML($content);
        $pdf->setTotalCount($total_count);
        $contentPDF = $pdf->Output('', 'S');

        $firstname = $User->fields['firstname'];
        $realname  = $User->fields['realname'];

        $nombre_completo = trim($firstname . ' ' . $realname);

        $prefix= '#' . $ticket_id . '_';
        
        if($ticket_id === ""){
            $prefix= '';
        }
        
        // Se realiza el proceso de asignación de etiquetado automático
        if($ticket_id !== "" && $DB->tableExists("glpi_plugin_documenso_bridgeconfigs")){
            $query_ticket_users= "SELECT * FROM glpi_tickets_users WHERE tickets_id = '".$ticket_id."';";
            $result= $DB->doQuery($query_ticket_users);
            while ($row = $DB->fetchAssoc($result)) {
                if($row["users_id"] == $users_id){

                    // REQUESTER    
                    if($row["type"] == 1){
                        $category_id= $requester["id"];
                    }
                        
                    // OBSERVER
                    else if($row["type"] == 3){
                        $category_id= $observer["id"];
                    }
                }
            }
        }

        $filename= $prefix . str_replace(' ', '_', strtolower($nombre_completo));

        // NOMBRE DE ARCHIVO PDF
        file_put_contents(GLPI_UPLOAD_DIR . '/' . $filename . '.pdf', $contentPDF);
        $documents_id = self::createDocument($filename, $category_id);

        $export = new self();
        $export->add([
            'users_id'     => $users_id,
            'date_mod'     => date('Y-m-d H:i:s'),
            'num'          => $num,
            'refnumber'    => $refnumber,
            'authors_id'   => Session::getLoginUserID(),
            'documents_id' => $documents_id,
        ]);

        // SE SUBE EL DOCUMENTO AL TICKET
        if ($ticket_id !== "") {
            $ticket = new Ticket();
            if ($ticket->getFromDB($ticket_id)) {
                $doc_item = new Document_Item();
                $doc_item->add([
                    'documents_id' => $documents_id, // El ID del documento
                    'itemtype'     => 'Ticket',           // Tipo de objeto al que se vincula
                    'items_id'     => $ticket_id,     // El ID del ticket (tu "id")
                ]);
            }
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
     * Store Document into GLPi DB
     * @param string $refnumber
     * @param integer $document_category_id Identificador de la categoría de documento.
     * @return integer id of Document
     */
    public static function createDocument($refnumber, $document_category_id)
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

    /**
     * Get all used items for user
     * @param integer $ID ID of user
     * @return array
     */
    public static function getAllUsedItemsForUser($ID)
    {
        /**
         * @var DBmysql $DB
         * @var array $CFG_GLPI
         */
        global $DB, $CFG_GLPI;

        $items = [];

        foreach ($CFG_GLPI['linkuser_types'] as $itemtype) {
            if (!($item = getItemForItemtype($itemtype))) {
                continue;
            }
            if ($item->canView()) {
                $itemtable = getTableForItemType($itemtype);
                $criteria  = [
                    'FROM'  => $itemtable,
                    'WHERE' => ['users_id' => $ID],
                ];

                if ($item->maybeTemplate()) {
                    $criteria['WHERE']['is_template'] = '0';
                }
                if ($item->maybeDeleted()) {
                    $criteria['WHERE']['is_deleted'] = '0';
                }
                $result = $DB->request($criteria);

                $type_name = $item->getTypeName();

                if (count($result) > 0) {
                    foreach ($result as $data) {
                        $items[$itemtype][] = $data;
                    }
                }
            }
        }

        // Consumables
        $consumables = $DB->request(
            [
                'SELECT' => ['name', 'otherserial'],
                'FROM'   => ConsumableItem::getTable(),
                'WHERE'  => [
                    'id' => new QuerySubQuery(
                        [
                            'SELECT' => 'consumableitems_id',
                            'FROM'   => Consumable::getTable(),
                            'WHERE'  => [
                                'itemtype' => User::class,
                                'items_id' => $ID,
                            ],
                        ],
                    ),
                ],
            ],
        );

        foreach ($consumables as $data) {
            $items['ConsumableItem'][] = $data;
        }

        // Custom Assets
        $definitions = AssetDefinitionManager::getInstance()->getDefinitions();
        foreach ($definitions as $definition) {
            $itemtype = $definition->getAssetClassName();
            $item = getItemForItemtype($itemtype);
            if ($item && $item->canView()) {
                $criteria  = [
                    'FROM'  => 'glpi_assets_assets',
                    'WHERE' => ['users_id' => $ID, 'assets_assetdefinitions_id' => $definition->getID()],
                ];
                $result = $DB->request($criteria);

                foreach ($result as $data) {
                    $items[$itemtype][] = $data;
                }
            }
        }

        return $items;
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

    /**
     * Install all necessary tables for the plugin
     *
     * @return boolean True if success
     */
    public static function install(Migration $migration)
    {
        /** @var DBmysql $DB */
        global $DB;

        $default_charset   = DBConnection::getDefaultCharset();
        $default_collation = DBConnection::getDefaultCollation();
        $default_key_sign  = DBConnection::getDefaultPrimaryKeySignOption();

        $table = getTableForItemType(self::class);

        if (!$DB->tableExists($table)) {
            $migration->displayMessage("Installing $table");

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
        }

        return true;
    }

    /**
     * Uninstall previously installed tables of the plugin
     *
     * @return boolean True if success
     */
    public static function uninstall()
    {
        /** @var DBmysql $DB */
        global $DB;

        $table = getTableForItemType(self::class);

        $query = 'DROP TABLE IF EXISTS  `' . $table . '`';
        $DB->doQuery($query);

        return true;
    }
}
