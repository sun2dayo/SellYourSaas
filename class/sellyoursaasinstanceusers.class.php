<?php
/* Copyright (C) 2004-2023 Laurent Destailleur  <eldy@users.sourceforge.net>
 * Copyright (C) 2026      Dolisys
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 *	\file       htdocs/sellyoursaas/class/sellyoursaasinstanceusers.class.php
 *	\ingroup    sellyoursaas
 *	\brief      Users of a customer instance (remote database): list, support user, enable/disable, reset password.
 *
 *	The code was in backoffice/instance_users.php. It is now here so the same logic can be used by the page,
 *	by a scheduled job (e.g. remove a support user after a delay) or by another backoffice screen.
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/security2.lib.php';


/**
 *	Class to manage users of a customer instance
 */
class SellYourSaasInstanceUsers
{
	/** @var DoliDB Master database */
	public $db;
	/** @var Contrat Contract of the instance */
	public $contract;
	/** @var DoliDB|null Database of the instance */
	public $remotedb = null;
	/** @var string Table prefix of the instance */
	public $prefix_db = 'llx_';
	/** @var string 'dolibarr' or 'glpi' */
	public $apptype = 'dolibarr';
	/** @var string */
	public $error = '';
	/** @var string[] */
	public $errors = array();
	/** @var string[] Non blocking messages (to show as warnings) */
	public $warnings = array();

	/**
	 * Constructor
	 *
	 * @param	DoliDB		$db			Master database
	 * @param	Contrat		$contract	Contract of the instance (with array_options loaded)
	 */
	public function __construct($db, $contract)
	{
		$this->db = $db;
		$this->contract = $contract;
		$this->prefix_db = (empty($contract->array_options['options_prefix_db']) ? 'llx_' : $contract->array_options['options_prefix_db']);
		$this->apptype = (preg_match('/glpi.*\.cloud/', (string) $contract->ref_customer) ? 'glpi' : 'dolibarr');
	}

	/**
	 * Open the connection to the database of the instance
	 *
	 * @return	DoliDB|null		Remote database handler, or null if not possible (undeployed instance or connection failure)
	 */
	public function connect()
	{
		global $conf, $langs;

		if (is_object($this->remotedb) && $this->remotedb->connected) {
			return $this->remotedb;
		}
		$o = $this->contract->array_options;
		if (isset($o['options_deployment_status']) && $o['options_deployment_status'] === 'undeployed') {
			$this->error = 'InstanceUndeployed';
			return null;
		}
		$port_db = (!empty($o['options_port_db']) ? $o['options_port_db'] : 3306);
		$newdb = getDoliDBInstance($conf->db->type, $o['options_hostname_db'], $o['options_username_db'], $o['options_password_db'], $o['options_database_db'], $port_db);
		if (!is_object($newdb) || !$newdb->connected) {
			$langs->load("sellyoursaas@sellyoursaas");
			$this->error = $langs->trans("FailedToConnectMayBeOldInstance");
			return null;
		}
		$newdb->prefix_db = $this->prefix_db;
		$this->remotedb = $newdb;
		return $newdb;
	}

	/**
	 * Close the connection to the database of the instance
	 *
	 * @return void
	 */
	public function close()
	{
		if (is_object($this->remotedb) && $this->remotedb->connected) {
			$this->remotedb->close();
		}
		$this->remotedb = null;
	}

	/**
	 * Login of the support user (setup of the master)
	 *
	 * @return	string
	 */
	public static function supportLogin()
	{
		return getDolGlobalString('SELLYOURSAAS_LOGIN_FOR_SUPPORT');
	}

	/**
	 * Hash a password the way the instance does (its MAIN_SECURITY_HASH_ALGO and MAIN_SECURITY_SALT)
	 *
	 * @param	string	$password	Clear password
	 * @return	string				Hash for the instance
	 */
	private function remoteHash($password)
	{
		global $conf;

		$newdb = $this->remotedb;
		// Save setup and init env to have dol_hash ok for target instance
		$savMAIN_SECURITY_HASH_ALGO = getDolGlobalString('MAIN_SECURITY_HASH_ALGO');
		$savMAIN_SECURITY_SALT = getDolGlobalString('MAIN_SECURITY_SALT');

		foreach (array('MAIN_SECURITY_HASH_ALGO', 'MAIN_SECURITY_SALT') as $name) {
			$sql = "SELECT value FROM ".$this->prefix_db."const WHERE name = '".$newdb->escape($name)."' ORDER BY entity LIMIT 1";
			$resql = $newdb->query($sql);
			if ($resql) {
				$obj = $newdb->fetch_object($resql);
				if ($obj) {
					$conf->global->$name = $obj->value;
				}
			} else {
				$this->warnings[] = "Failed to get remote ".$name;
			}
		}

		// Calculate hash using remote setup
		$hash = dol_hash($password);

		// Restore current setup
		$conf->global->MAIN_SECURITY_HASH_ALGO = $savMAIN_SECURITY_HASH_ALGO;
		$conf->global->MAIN_SECURITY_SALT = $savMAIN_SECURITY_SALT;

		return $hash;
	}

	/**
	 * List the users of the instance
	 *
	 * @param	array<string,string>	$search		Filters (rowid, login, lastname, firstname, admin, email)
	 * @param	string					$sortfield	Sort field
	 * @param	string					$sortorder	Sort order
	 * @return	array<int,stdClass>|int				Array of records (rowid, login, lastname, firstname, admin, email, pass, pass_crypted,
	 *												datec, datem, datelastlogin, fk_soc, fk_socpeople, fk_member, entity, statut), <0 if KO
	 */
	public function fetchAll($search = array(), $sortfield = 'rowid', $sortorder = 'ASC')
	{
		$newdb = $this->connect();
		if (!$newdb) {
			return -1;
		}
		$prefix_db = $this->prefix_db;
		$sortfield = (preg_match('/^[a-z_]+$/i', (string) $sortfield) ? $sortfield : 'rowid');
		$sortorder = (strtoupper((string) $sortorder) === 'DESC' ? 'DESC' : 'ASC');

		$resql = false;
		if ($this->apptype == 'dolibarr') {
			$sql = "SELECT rowid, login, lastname, firstname, admin, email, pass, pass_crypted, datec, tms as datem, datelastlogin, fk_soc, fk_socpeople, fk_member, entity, statut";
			$sql .= " FROM ".$prefix_db."user";
			$sql .= " WHERE 1 = 1";
			$key = 'rowid';
			if (!empty($search[$key])) {
				$sql .= natural_search($key, $search[$key], 1);
			}
			foreach (array('login', 'lastname', 'firstname', 'admin', 'email') as $key) {
				if (!empty($search[$key])) {
					$sql .= natural_search($key, $search[$key], 0);
				}
			}
			$sql .= $newdb->order($sortfield, $sortorder);

			$resql = $newdb->query($sql);
			if (empty($resql)) {	// Alternative for Dolibarr 3.7-
				$sql = "SELECT rowid, login, lastname as lastname, firstname, admin, email, pass, pass_crypted, datec, tms as datem, datelastlogin, fk_societe, fk_socpeople, fk_member, entity, statut";
				$sql .= " FROM ".$prefix_db."user as t ";
				$sql .= $newdb->order($sortfield, $sortorder);
				$resql = $newdb->query($sql);
				if (empty($resql)) {	// Alternative for Dolibarr 3.3-
					$sql = "SELECT rowid, login, nom as lastname, prenom as firstname, admin, email, pass, pass_crypted, datec, tms as datem, datelastlogin, fk_societe, fk_socpeople, fk_member, entity, statut";
					$sql .= " FROM ".$prefix_db."user as t";
					$sql .= $newdb->order($sortfield, $sortorder);
					$resql = $newdb->query($sql);
				}
			}
		} elseif ($this->apptype == 'glpi') {
			$sql = "SELECT gu.id AS rowid, gu.name as login, gu.realname as lastname, gu.firstname,";
			$sql .= " GROUP_CONCAT(DISTINCT IF(gp.interface = 'central', 'central', NULL)) AS admin,";
			$sql .= " GROUP_CONCAT(DISTINCT gue.email) AS email,";
			$sql .= " '' as pass, gu.password as pass_crypted, gu.date_creation as datec, gu.date_mod as datem, gu.last_login AS datelastlogin, 0 as nu1, 0 as nu2, 0 as nu3, gu.entities_id as entity, gu.is_active as statut";
			$sql .= " FROM glpi_users as gu LEFT JOIN glpi_profiles_users AS gpu ON gu.id = gpu.users_id";
			$sql .= " LEFT JOIN glpi_profiles as gp ON gpu.profiles_id = gp.id LEFT JOIN glpi_useremails AS gue ON gue.users_id = gu.id";
			$sql .= " WHERE gu.is_deleted = 0";
			$key = 'rowid';
			if (isset($search[$key])) {
				$sql .= natural_search($key, $search[$key], 1);
			}
			$key = 'login';
			if (isset($search[$key])) {
				$sql .= natural_search($key, $search[$key], 0);
			}
			$key = 'lastname';
			if (isset($search[$key])) {
				$sql .= natural_search('realname', $search[$key], 0);
			}
			$key = 'firstname';
			if (isset($search[$key])) {
				$sql .= natural_search($key, $search[$key], 0);
			}
			$key = 'admin';
			if (isset($search[$key])) {
				$sql .= natural_search('gp.interface', $search[$key], 0);
			}
			$key = 'email';
			if (isset($search[$key])) {
				$sql .= natural_search($key, $search[$key], 0);
			}
			$sql .= " GROUP BY rowid, login, realname, firstname, pass, pass_crypted, datec, datem, datelastlogin, nu1, nu2, nu3, entity, statut";
			$sql .= $newdb->order($sortfield, $sortorder);
			$resql = $newdb->query($sql);
		}

		if (!$resql) {
			$this->error = $newdb->lasterror();
			return -2;
		}
		$records = array();
		while ($obj = $newdb->fetch_object($resql)) {
			$records[] = $obj;
		}
		$newdb->free($resql);
		return $records;
	}

	/**
	 * Create the support user (SELLYOURSAAS_LOGIN_FOR_SUPPORT) on the instance, with all permissions
	 *
	 * @param	int		$dateendvalidity	If > 0, the user can no longer log in after this date (Dolibarr instances)
	 * @return	array{id:int,login:string,password:string}|int	Login and clear password of the created user, <0 if KO (-3 = already exists,
	 *															-4 = end of validity could not be set, user removed)
	 */
	public function createSupportUser($dateendvalidity = 0)
	{
		global $conf, $langs;

		$newdb = $this->connect();
		if (!$newdb) {
			return -1;
		}
		$prefix_db = $this->prefix_db;

		// Get login and password for support
		$loginforsupport = self::supportLogin();
		if ($loginforsupport === '') {
			$this->error = 'SELLYOURSAAS_LOGIN_FOR_SUPPORT not defined';
			return -1;
		}

		$password = getDolGlobalString('SELLYOURSAAS_SUPPORT_DEFAULT_PASSWORD');
		if (empty($password)) {
			$password = getRandomPassword(false);
		}
		$password_crypted_for_remote = '';
		if ($this->apptype == 'dolibarr') {
			$password_crypted_for_remote = $this->remoteHash($password);
		}

		// Set language to use for notes on the user we will create.
		$newlangs = new Translate('', $conf);
		$this->contract->fetch_thirdparty();
		$newlangs->setDefaultLang($this->contract->thirdparty->default_lang);
		$newlangs->load("sellyoursaas@sellyoursaas");

		$private_note = $newlangs->trans("NoteForSupportUser");
		$emailsupport = getDolGlobalString('SELLYOURSAAS_MAIN_EMAIL');
		$signature = '--<br>Support team';

		$idofcreateduser = 0;
		if ($this->apptype == 'dolibarr') {
			$sql = "INSERT INTO ".$prefix_db."user(login, lastname, admin, pass, pass_crypted, entity, datec, email, signature, api_key, note_private)";
			$sql .= " VALUES('".$newdb->escape($loginforsupport)."', '".$newdb->escape($loginforsupport)."', 1,";
			$sql .= " null,";
			$sql .= " '".$newdb->escape($password_crypted_for_remote)."', ";
			$sql .= " 0, '".$newdb->idate(dol_now())."', '".$newdb->escape($emailsupport)."', '".$newdb->escape($signature)."', ";
			$sql .= " null, '".$newdb->escape($private_note)."')";	// no api_key derived from the password (it would be readable in the instance and in SQL logs)
			$resql = $newdb->query($sql);
			if (!$resql) {
				if ($newdb->lasterrno() == 'DB_ERROR_RECORD_ALREADY_EXISTS') {
					$this->error = 'ErrorRecordAlreadyExists';
					return -3;
				}
				// On old dolibarr version, note_private did not exist
				$sql = "INSERT INTO ".$prefix_db."user(login, lastname, admin, pass, pass_crypted, entity, datec, email, signature, api_key)";
				$sql .= " VALUES('".$newdb->escape($loginforsupport)."', '".$newdb->escape($loginforsupport)."', 1,";
				$sql .= " null,";
				$sql .= " '".$newdb->escape($password_crypted_for_remote)."', ";
				$sql .= " 0, '".$newdb->idate(dol_now())."', '".$newdb->escape($emailsupport)."', '".$newdb->escape($signature)."', ";
				$sql .= " null)";
				$resql = $newdb->query($sql);
				if (!$resql) {
					if ($newdb->lasterrno() == 'DB_ERROR_RECORD_ALREADY_EXISTS') {
						$this->error = 'ErrorRecordAlreadyExists';
						return -3;
					}
					$this->error = $newdb->lasterror();
					return -2;
				}
			}
			$idofcreateduser = (int) $newdb->last_insert_id($prefix_db.'user');

			// End of validity: the instance refuses the login after this date, even if the user is not removed
			if ($dateendvalidity > 0 && $idofcreateduser > 0) {
				$sql = "UPDATE ".$prefix_db."user SET dateendvalidity = '".$newdb->idate($dateendvalidity)."' WHERE rowid = ".((int) $idofcreateduser);
				if (!$newdb->query($sql)) {
					// A support user without end of validity must not stay: remove it and report the error
					$this->error = 'Failed to set the end of validity of the support user: '.$newdb->lasterror();
					$newdb->query("DELETE FROM ".$prefix_db."user_rights WHERE fk_user = ".((int) $idofcreateduser));
					$newdb->query("DELETE FROM ".$prefix_db."user WHERE rowid = ".((int) $idofcreateduser));
					return -4;
				}
			}

			// Add all permissions on support user
			$edituser = new User($newdb);
			$edituser->id = $idofcreateduser;
			$edituser->entity = 0;
			$resaddright = $edituser->addrights(0, 'allmodules', '', 0, 1);
			if ($resaddright <= 0) {
				$this->warnings[] = 'Failed to set all permissions : '.$edituser->error;
			}
		} elseif ($this->apptype == 'glpi') {
			$sql = "INSERT INTO glpi_users(name, password, authtype, date_mod, password_last_update, is_active)";
			$sql .= " VALUES('".$newdb->escape($loginforsupport)."',";
			$sql .= " '".$newdb->escape(md5($password))."',";
			$sql .= " 1,";
			$sql .= " '".$newdb->idate(dol_now())."', ";
			$sql .= " '".$newdb->idate(dol_now())."', ";
			$sql .= " 1";
			$sql .= ")";
			$resql = $newdb->query($sql);
			if (!$resql) {
				if ($newdb->lasterrno() == 'DB_ERROR_RECORD_ALREADY_EXISTS') {
					$this->error = 'ErrorRecordAlreadyExists';
					return -3;
				}
				$this->error = $newdb->lasterror();
				return -2;
			}
			$idofcreateduser = (int) $newdb->last_insert_id('glpi_users', 'id');
			if ($idofcreateduser > 0) {
				$sql = "insert into glpi_profiles_users(users_id, profiles_id, entities_id, is_recursive) VALUES(".((int) $idofcreateduser).", 4, 0, 1)";
				$newdb->query($sql);
			}
		}

		return array('id' => $idofcreateduser, 'login' => $loginforsupport, 'password' => $password);
	}

	/**
	 * Remove the support user (SELLYOURSAAS_LOGIN_FOR_SUPPORT) from the instance
	 *
	 * @return	int		>0 if OK, <0 if KO
	 */
	public function deleteSupportUser()
	{
		global $hookmanager;

		$newdb = $this->connect();

		// Hook (also called when the connection fails, as before)
		if (!is_object($hookmanager)) {
			include_once DOL_DOCUMENT_ROOT.'/core/class/hookmanager.class.php';
			$hookmanager = new HookManager($this->db);
			$hookmanager->initHooks(array('contractcard'));
		}
		$parameters = array('newdb' => $newdb);
		$action = 'deletesupportuser';
		$reshook = $hookmanager->executeHooks('sellYourSaasDeleteSupportUser', $parameters, $this->contract, $action);
		if ($reshook < 0) {
			$this->warnings = array_merge($this->warnings, array_filter(array_merge(array($hookmanager->error), (array) $hookmanager->errors)));
		}

		if (!$newdb) {
			return -1;
		}

		$loginforsupport = self::supportLogin();
		if ($loginforsupport === '') {
			$this->error = 'SELLYOURSAAS_LOGIN_FOR_SUPPORT not defined';
			return -1;
		}
		$prefix_db = $this->prefix_db;
		if ($this->apptype == 'dolibarr') {
			$sqls = array(
				"DELETE FROM ".$prefix_db."user_rights where fk_user IN (SELECT rowid FROM ".$prefix_db."user WHERE login = '".$newdb->escape($loginforsupport)."')",
				"DELETE FROM ".$prefix_db."user WHERE login = '".$newdb->escape($loginforsupport)."'",
			);
		} else {
			$sqls = array(
				"DELETE FROM glpi_profiles_users WHERE users_id = (SELECT id FROM glpi_users WHERE name = '".$newdb->escape($loginforsupport)."')",
				"DELETE FROM glpi_users WHERE name = '".$newdb->escape($loginforsupport)."'",
			);
		}
		foreach ($sqls as $sql) {
			if (!$newdb->query($sql)) {
				$this->error = $newdb->lasterror();
				return -2;
			}
		}
		return 1;
	}

	/**
	 * Is the support user present on the instance?
	 *
	 * @return	int		1 = yes, 0 = no, <0 if KO
	 */
	public function hasSupportUser()
	{
		$newdb = $this->connect();
		$loginforsupport = self::supportLogin();
		if (!$newdb || $loginforsupport === '') {
			return -1;
		}
		if ($this->apptype == 'dolibarr') {
			$sql = "SELECT rowid FROM ".$this->prefix_db."user WHERE login = '".$newdb->escape($loginforsupport)."'";
		} else {
			$sql = "SELECT id as rowid FROM glpi_users WHERE name = '".$newdb->escape($loginforsupport)."'";
		}
		$resql = $newdb->query($sql);
		if (!$resql) {
			$this->error = $newdb->lasterror();
			return -2;
		}
		return ($newdb->num_rows($resql) > 0 ? 1 : 0);
	}

	/**
	 * Enable or disable a user of the instance
	 *
	 * @param	int		$remoteid	Id of the user in the instance
	 * @param	int		$status		1 = enable, 0 = disable
	 * @return	int					>0 if OK, <0 if KO
	 */
	public function setStatus($remoteid, $status)
	{
		$newdb = $this->connect();
		if (!$newdb) {
			return -1;
		}
		// TODO Set definition to disable a user into the package
		if ($this->apptype == 'dolibarr') {
			$sql = "UPDATE ".$this->prefix_db."user set statut=".($status ? 1 : 0)." WHERE rowid = ".((int) $remoteid);
		} else {
			$sql = "UPDATE glpi_users set is_active = ".($status ? 1 : 0)." WHERE id = ".((int) $remoteid);
		}
		if (!$newdb->query($sql)) {
			$this->error = $newdb->lasterror();
			return -2;
		}
		return 1;
	}

	/**
	 * Set a new password for a user of the instance
	 *
	 * @param	int				$remoteid	Id of the user in the instance
	 * @param	string			$password	New clear password
	 * @param	Packages|null	$package	Package of the instance (its sqlpasswordreset is used when defined)
	 * @return	int							>0 if OK, <0 if KO
	 */
	public function resetPassword($remoteid, $password, $package = null)
	{
		$newdb = $this->connect();
		if (!$newdb) {
			return -1;
		}
		$password_crypted_for_remote = '';
		if ($this->apptype == 'dolibarr') {
			$password_crypted_for_remote = $this->remoteHash($password);
		}

		// TODO Set definition to update password of a userinto the package
		if (is_object($package) && !empty($package->sqlpasswordreset)) {
			$substitutionarray = array(
				// the clear password is not stored when the package template also sets the hash
				'__NEWUSERPASSWORD__' => (strpos($package->sqlpasswordreset, '__NEWUSERPASSWORDCRYPTED__') !== false && $password_crypted_for_remote !== '' ? '' : $newdb->escape($password)),
				'__NEWUSERPASSWORDCRYPTED__' => $newdb->escape($password_crypted_for_remote),
				'__REMOTEUSERID__' => (int) $remoteid
			);
			$sql = make_substitutions($package->sqlpasswordreset, $substitutionarray);
		} elseif ($this->apptype == 'dolibarr') {
			$sql = "UPDATE ".$this->prefix_db."user set pass = NULL, pass_crypted = '".$newdb->escape($password_crypted_for_remote)."' where rowid = ".((int) $remoteid);
		} else {
			$sql = "UPDATE glpi_users set password = '".$newdb->escape(md5($password))."' WHERE id = ".((int) $remoteid);
		}
		if (!$newdb->query($sql)) {
			$this->error = $newdb->lasterror();
			return -2;
		}
		return 1;
	}
}
