<?php
/** Adminer - Compact database management
* @link https://www.adminer.org/
* @author Jakub Vrana, https://www.vrana.cz/
* @copyright 2007 Jakub Vrana
* @license https://www.apache.org/licenses/LICENSE-2.0 Apache License, Version 2.0
* @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License, version 2 (one or other)
* @version 6.3.3
*/
// this is matched by compile.php

namespace Adminer;

if (isset($_GET["status"])) {
	$_GET["variables"] = $_GET["status"];
}
if (isset($_GET["import"])) {
	$_GET["sql"] = $_GET["import"];
}
?>
<?php
// this is matched by compile.php
 // must be first, the coverage doesn't cover the files compiled before it starts
?>
<?php
const VERSION = "6.3.3";

?>
<?php
error_reporting(24575); // all but E_DEPRECATED (overriding mysqli methods without types is deprecated)
set_error_handler(function ($errno, $errstr) {
	// "Undefined array key" mutes $_GET["q"] if there's no ?q=
	// "Undefined offset" and "Undefined index" are older messages for the same thing
	return !!preg_match('~^Undefined (array key|offset|index)~', $errstr);
}, E_WARNING | E_NOTICE); // warning since PHP 8.0


// disable filter.default
if (!preg_match('~^(unsafe_raw)?$~', ini_get("filter.default")) || ini_get("filter.default_flags")) {
	foreach (array('_GET', '_POST', '_COOKIE', '_SERVER') as $val) {
		$unsafe = filter_input_array(constant("INPUT$val"), FILTER_UNSAFE_RAW);
		if ($unsafe) {
			$$val = $unsafe;
		}
	}
}

// Adminer sends only string cookies, an array would break the code reading them and the user couldn't get rid of it from inside Adminer
$_COOKIE = array_filter($_COOKIE, 'is_scalar');

if (function_exists("mb_internal_encoding")) {
	mb_internal_encoding("8bit");
}

?>
<?php
// This file is used both in Adminer and Adminer Editor.

/** Get database connection
* @param ?Db $connection2 custom connection to use instead of the default
* @return Db
*/
function connection(?Db $connection2 = null) {
	// can be used in customization, Db::$instance is minified
	return ($connection2 ?: Db::$instance);
}

/** Get Adminer object
* @return Adminer|Plugins
*/
function adminer() {
	return Adminer::$instance;
}

/** Get Driver object */
function driver(): Driver {
	return Driver::$instance;
}

/** Connect to the database */
function connect(): ?Db {
	$credentials = adminer()->credentials();
	$return = Driver::connect($credentials[0], $credentials[1], $credentials[2]);
	return (is_object($return) ? $return : null);
}

/** Unescape database identifier
* @param string $idf text inside ``
*/
function idf_unescape(string $idf): string {
	if (!preg_match('~^[`\'"[]~', $idf)) {
		return $idf;
	}
	$last = substr($idf, -1);
	return str_replace($last . $last, $last, substr($idf, 1, -1));
}

/** Shortcut for connection()->quote($string) */
function q(string $string): string {
	return connection()->quote($string);
}

/** Get a possibly missing item from a possibly missing array
* idx($row, $key) is better than $row[$key] ?? null because PHP will report error for undefined $row
* @param ?mixed[] $array
* @param array-key $key
* @param mixed $default
* @return mixed
*/
function idx(?array $array, $key, $default = null) {
	return ($array && array_key_exists($key, $array) ? $array[$key] : $default);
}

/** Remove non-digits from a string; used instead of intval() to not corrupt big numbers
* @return numeric-string
*/
function number(string $val): string {
	return preg_replace('~[^0-9]+~', '', $val);
}

/** Get regular expression to match integer types */
function int_type(): string {
	// int2, int4, int8 are returned by pg_field_type()
	return '(tiny|small|medium|big)?int(eger|\d)?';
}

/** Get regular expression to match numeric types */
function number_type(): string {
	// the type names are listed instead of matching substrings so that e.g. int4range, interval and point are not treated as numbers
	// the outer parentheses are the delimiters if the expression is passed to preg_match() alone; the expression is used also by JavaScript
	return '(^(' . int_type() . '|decimal|numeric|number|real|(binary_|half_|scaled_)?float\d?|(binary_)?double( precision)?|(small)?money)$)';
}

/** Get regular expression to match text types */
function text_type(): string {
	// enum and set exist only in MySQL, elsewhere they can be the name of a user type
	return 'char|text' . (JUSH == "sql" ? '|enum|set' : '');
}

/** Get regular expression to match MySQL geometry types */
function geometry_type(): string {
	// anchored to not match a foreign key to e.g. table points; MySQL 8 reports geometrycollection as geomcollection
	return '^(geom|(multi)?(point|linestring|polygon))[a-z]*$';
}

/** Check whether the type is a user type, e.g. an enum in PostgreSQL */
function is_user_type(string $type): bool {
	return in_array($type, idx(driver()->structuredTypes(), lang(0), array()));
}

/** Get full type for SQL with a quoted user type
* @param Field $field
*/
function full_type_sql(array $field): string {
	$type = $field["type"];
	return (is_user_type($type) ? idf_escape($type) . substr($field["full_type"], strlen($type)) : $field["full_type"]);
}

/** Check whether it makes sense to search the field for the value when searching in all columns
* @param Field $field
* @param array{op: string, val: string} $val
*/
function is_searchable(array $field, array $val): bool {
	if (!isset($field["privileges"]["where"])) {
		return false;
	}
	if (preg_match('~NULL$~', $val["op"])) {
		return true; // the value is not used
	}
	$type = $field["type"];
	$search = $val["val"];
	// MySQL blobs are not listed, they are displayed as text; vector is anchored to not match the PostgreSQL tsvector
	// binary is anchored to not match the Oracle binary_float and binary_double
	$binary = 'binary$|bytea|raw|image|bfile|^vector$'
		. (JUSH == "mssql" ? '|^timestamp$' : '|^bit') // MS SQL timestamp is a row version, its bit is a boolean displayed as 0 and 1
		. (JUSH == "oracle" ? '|^blob|^long|rowid' : '') // Oracle can compare none of its binary LOBs with a string
	;
	if (preg_match("~$binary~", $type)) {
		return false; // the value is displayed encoded or it can't be compared with a string at all
	}
	if (JUSH == "pgsql" && !preg_match('~' . text_type() . '~', $type)) {
		$null = "CAST(NULL AS $type)";
		if (driver()->convertSearch($null, $val, $field) == $null) { // a column converted to text can be compared with anything
			if ($val["op"] == "SQL") {
				return false; // don't try the condition, it could have side effects
			}
			static $searchable = array();
			$query = "SELECT " . adminer()->selectSearchCondition($null, $val["op"] ?: "IN", $search); // Editor sends no operator for IN
			if (!isset($searchable[$query])) {
				$searchable[$query] = !!connection()->query($query); // comparing with an invalid value fails even for NULL
			}
			return $searchable[$query];
		}
	}
	if (preg_match(number_type(), $type)) {
		$number = '-?\d+(\.\d+)?';
		$more = '';
		if (preg_match('~IN$~', $val["op"])) {
			$search = preg_replace('~^\s*\(\s*(.*?)\s*\)\s*$~s', '\1', $search); // the parentheses are optional
			$more = "( *, *$number)*";
		} elseif ($val["op"] == "BETWEEN") {
			$more = "\\s+AND\\s+$number";
		}
		return preg_match('~^' . $number . $more . '$~i', $search);
	}
	if (preg_match('~^(small)?date|^timestamp~', $type)) {
		return preg_match('~^\d+-\d+-\d+~', $search);
	}
	if (preg_match('~^time~', $type)) {
		return preg_match('~^\d+:\d+~', $search);
	}
	if (preg_match('~^bool~', $type) || (JUSH == "mssql" && $type == "bit")) { // MS SQL has no boolean type, bit holds 0 and 1
		return preg_match('~^(t|f|true|false|[01])$~i', $search);
	}
	return true; // unknown types are searched, the driver converts them to text
}

/** Escape or unescape string to use inside form [] */
function bracket_escape(string $idf, bool $back = false): string {
	// escape brackets inside name="x[]"; = would be treated as the end of the parameter name
	static $trans = array(':' => ':1', ']' => ':2', '[' => ':3', '"' => ':4', '=' => ':5');
	return strtr($idf, ($back ? array_flip($trans) : $trans));
}

/** Escape string to use in a query string */
function url_escape(?string $string): string {
	// unlike urlencode(), escapes only the characters misinterpreted by PHP or by the URL syntax and those rewritten by the browser
	/** @var string[] */ static $trans = array();
	if (!$trans) {
		$trans = array(' ' => '+');
		// "'<> are rewritten by the browser, #%&+=? are significant in the URL or in PHP
		foreach (str_split("\"'<>#%&+=?" . ini_get("arg_separator.input")) as $char) {
			$trans[$char] = sprintf('%%%02X', ord($char));
		}
		for ($i = 0; $i < 256; $i++) {
			if ($i < 32 || $i > 126) { // control characters are removed by the browser, the rest is not ASCII
				$trans[chr($i)] = sprintf('%%%02X', $i);
			}
		}
	}
	return strtr((string) $string, $trans);
}

/** Check if connection has at least the given version
* @param string|float $version required version
* @param string|float $maria_db required MariaDB version
*/
function min_version($version, $maria_db = "", ?Db $connection2 = null): bool {
	$connection2 = connection($connection2);
	$server_info = $connection2->server_info;
	if ($maria_db && preg_match('~([\d.]+)-MariaDB~', $server_info, $match)) {
		$server_info = $match[1];
		$version = $maria_db;
	}
	return $version && version_compare($server_info, $version) >= 0;
}

/** Get connection charset */
function charset(Db $connection): string {
	return (min_version("5.5.3", 0, $connection) ? "utf8mb4" : "utf8"); // SHOW CHARSET would require an extra query
}

/** Set PHP ini value if ini_set() is not disabled
* @param string|int|float|bool|null $value
* @return string|false false on failure
*/
function ini_set(string $option, $value) {
	return (function_exists('ini_set') ? \ini_set($option, $value) : false);
}

/** Get INI boolean value */
function ini_bool(string $ini): bool {
	$val = ini_get($ini);
	return (preg_match('~^(on|true|yes)$~i', $val) || (int) $val); // boolean values set by php_value are strings
}

/** Get INI bytes value */
function ini_bytes(string $ini): int {
	$val = ini_get($ini);
	switch (strtolower(substr($val, -1))) {
		case 'g':
			$val = (int) $val * 1024; // no break
		case 'm':
			$val = (int) $val * 1024; // no break
		case 'k':
			$val = (int) $val * 1024;
	}
	return $val;
}

/** Get the maximum number of rows that a form can send
* @param int $row number of inputs in one row
* @param int $other number of the other inputs
* @return int 0 if the number of fields is not limited
*/
function max_input_vars(int $row, int $other): int {
	$max = (int) ini_get("max_input_vars");
	return ($max ? (int) floor(($max - $other) / $row) : 0);
}

/** Get an error message about exceeding max_input_vars */
function max_input_vars_error(): string {
	$ini = "max_input_vars";
	return lang(1, "<b>$ini = " . ini_get($ini) . "</b>");
}

/** Check if SID is necessary */
function sid(): bool {
	static $return;
	if ($return === null) { // restart_session() defines SID
		$return = (SID && !($_COOKIE && ini_bool("session.use_cookies"))); // $_COOKIE - don't pass SID with permanent login
	}
	return $return;
}

/** Set password to session */
function set_password(string $vendor, ?string $server, string $username, ?string $password): void {
	if (is_string($password) && !$_COOKIE["adminer_key"]) { // the login form wasn't displayed in this browser session (permanent login, external login form)
		$params = session_get_cookie_params();
		$_COOKIE["adminer_key"] = rand_string();
		cookie("adminer_key", $_COOKIE["adminer_key"], $params["lifetime"]);
	}
	$_SESSION["pwds"][$vendor][$server][$username] = (is_string($password) ? array(encrypt_string($password, $_COOKIE["adminer_key"])) : $password);
}

/** Get password from session
* @return string|false|null null for missing password, false for expired password
*/
function get_password() {
	$return = get_session("pwds");
	if (is_array($return)) {
		$return = ($_COOKIE["adminer_key"]
			? decrypt_string($return[0], $_COOKIE["adminer_key"])
			: false
		);
	}
	return $return;
}

/** Get single value from database
* @return string|false|null false if error, null if the value is NULL
*/
function get_val(string $query, int $field = 0, ?Db $conn = null) {
	$conn = connection($conn);
	$result = $conn->query($query);
	if (!is_object($result)) {
		return false;
	}
	$row = $result->fetch_row();
	return ($row ? $row[$field] : false);
}

/** Get list of values from database
* @param array-key $column
* @return list<string>
*/
function get_vals(string $query, $column = 0): array {
	$return = array();
	$result = connection()->query($query);
	if (is_object($result)) {
		while ($row = $result->fetch_row()) {
			$return[] = $row[$column];
		}
	}
	return $return;
}

/** Get keys from first column and values from second
* @return string[]
*/
function get_key_vals(string $query, ?Db $connection2 = null, bool $set_keys = true): array {
	$connection2 = connection($connection2);
	$return = array();
	$result = $connection2->query($query);
	if (is_object($result)) {
		while ($row = $result->fetch_row()) {
			if ($set_keys) {
				$return[$row[0]] = $row[1];
			} else {
				$return[] = $row[0];
			}
		}
	}
	return $return;
}

/** Get all rows of result
* @return list<string[]> of associative arrays
*/
function get_rows(string $query, ?Db $connection2 = null, string $error = "<p class='error'>"): array {
	$conn = connection($connection2);
	$return = array();
	$result = $conn->query($query);
	if (is_object($result)) { // can return true
		while ($row = $result->fetch_assoc()) {
			$return[] = $row;
		}
	} elseif (!$result && !$connection2 && $error && (defined('Adminer\PAGE_HEADER') || $error == "-- ")) {
		echo $error . adminer()->error() . "\n";
	}
	return $return;
}

/** Find unique identifier of a row
* @param string[] $row
* @param Index[] $indexes
* @return string[]|void null if there is no unique identifier
*/
function unique_array(?array $row, array $indexes) {
	foreach ($indexes as $index) {
		if (preg_match("~^(PRIMARY|UNIQUE)$~", $index["type"]) && !$index["partial"] && !$index["invalid"]) {
			$return = array();
			foreach ($index["columns"] as $key) {
				if (!isset($row[$key])) { // NULL is ambiguous
					continue 2;
				}
				$return[$key] = $row[$key];
			}
			return $return;
		}
	}
}

/** Apply a function sent in the URL to a column identifier, ignore an unsupported function
* @param string $column escaped column identifier
* @param Field $field
*/
function where_function(?string $fun, string $column, array $field): string {
	if ($fun == "md5") { // used for values too long for the URL
		return driver()->md5($column, $field) ?: $column; // $column as for the other unknown functions
	}
	return (in_array($fun, driver()->functions) || in_array($fun, driver()->grouping) ? apply_sql_function($fun, $column) : $column);
}

/** Create SQL condition from parsed query string
* @param array{where:string[], null:list<string>, fun:string[], col:string[], val:string[]} $where parsed query string
* @param Field[] $fields
*/
function where(array $where, array $fields = array()): string {
	$return = array();
	foreach ((array) $where["where"] as $key => $val) {
		$key = bracket_escape($key, true); // true - back
		$column = idf_escape($key);
		$field = idx($fields, $key, array());
		$field_type = $field["type"];
		$is_binary = $field && (is_blob($field) || preg_match('~binary~', $field_type));
		$return[] = $column
			. ($is_binary && !is_utf8($val) ? " = " . driver()->quoteBinary($val) // the value is not converted to hexadecimal
				: (JUSH == "sql" && $field_type == "json" ? " = CAST(" . q($val) . " AS JSON)"
				: (JUSH == "pgsql" && preg_match('~^jsonb?$~', $field["full_type"]) ? "::jsonb = " . q($val) . "::jsonb"
				: (JUSH == "pgsql" && preg_match('~\.~', $field_type) ? "::text = " . q($val) // a type outside search_path, e.g. public.hstore, has its = operator outside it too
				: (JUSH == "sql" && is_numeric($val) && preg_match('~\.~', $val) ? " LIKE " . q($val) // LIKE because of floats but slow with ints
				: (JUSH == "mssql" && !preg_match('~datetime|^timestamp$~', $field_type) ? " LIKE " . q(preg_replace('~[_%[]~', '[\0]', $val)) // LIKE because of text
				: " = " . unconvert_field($field, q($val))))))))
		; //! enum and set
		if (JUSH == "sql" && preg_match('~char|text~', $field_type) && preg_match("~[^ -@]~", $val)) { // not just [a-z] to catch non-ASCII characters
			$return[] = "$column = " . q($val) . " COLLATE " . charset(connection()) . "_bin";
		}
	}
	foreach ((array) $where["null"] as $key) {
		$return[] = idf_escape($key) . " IS NULL";
	}
	// a condition with a function is indexed, the same column can be selected with two functions
	foreach ((array) $where["col"] as $i => $col) {
		$val = idx($where["val"], $i); // null if the value is NULL, the function is applied to the column in both cases
		$return[] = where_function(idx($where["fun"], $i), idf_escape($col), idx($fields, $col, array()))
			. ($val !== null ? " = " . q($val) : " IS NULL")
		;
	}
	return implode(" AND ", $return);
}

/** Get names of columns used in the WHERE condition in the URL
* @param Field[] $fields
* @return array<string, bool> keys are column names
* @uses $_GET["where"]
* @uses $_GET["null"]
* @uses $_GET["col"]
*/
function where_columns(array $fields): array {
	$return = array();
	foreach ((array) $_GET["null"] as $key) {
		$return[$key] = true;
	}
	foreach (array_keys((array) $_GET["where"]) as $key) {
		$return[bracket_escape($key, true)] = true; // true - back
	}
	foreach ((array) $_GET["col"] as $col) {
		$return[$col] = true;
	}
	return array_intersect_key($return, $fields); // the URL can contain a non-existent column
}

/** Create SQL condition from query string
* @param Field[] $fields
*/
function where_check(string $val, array $fields = array()): string {
	parse_str($val, $check);
	return where($check, $fields);
}

/** Create query string where condition from value
* @param int $i condition order
* @param string $column column identifier
*/
function where_link(int $i, string $column, ?string $value, string $operator = "="): string {
	$op = ($value !== null ? $operator : "IS NULL");
	return "&where[$i][col]=" . url_escape($column)
		// the first operator doesn't have to be sent, selectSearchProcess() uses it for a missing one
		. ($op != first(adminer()->operators()) ? "&where[$i][op]=" . url_escape($op) : "")
		. "&where[$i][val]=" . url_escape($value)
	;
}

/** Get select clause for convertible fields
* @param mixed[] $columns only keys are used
* @param Field[] $fields
* @param list<string> $select
*/
function convert_fields(array $columns, array $fields, array $select = array()): string {
	$return = "";
	foreach ($columns as $key => $val) {
		if ($select && !in_array(idf_escape($key), $select)) {
			continue;
		}
		$as = convert_field($fields[$key]);
		if ($as) {
			$return .= ", $as AS " . idf_escape($key);
		}
	}
	return $return;
}

/** Get path for a cookie */
function cookie_path(): string {
	return strtr(preg_replace('~\?.*~', '', $_SERVER["REQUEST_URI"]), array(";" => "%3B", "," => "%2C"));
}

/** Set cookie valid on current path
* @param int $lifetime number of seconds, 0 for session cookie, 2592000 - 30 days
*/
function cookie(string $name, ?string $value, int $lifetime = 2592000): void {
	header(
		"Set-Cookie: $name=" . rawurlencode($value)
			. ($lifetime ? "; expires=" . gmdate("D, d M Y H:i:s", time() + $lifetime) . " GMT" : "")
			. "; path=" . cookie_path()
			. (HTTPS ? "; secure" : "")
			. ($name == "adminer_import" ? "" : "; HttpOnly")
			. "; SameSite=lax",
		false
	);
}

/** Get plain text of a PHP error message */
function php_error_text(string $error): string {
	return (ini_bool("html_errors") ? html_entity_decode(strip_tags($error)) : $error); // docref_root adds a link after the function
}

/** Call a function and get the warnings and notices it raised instead of printing them
* @param callable(): void $callback
* @return list<string> plain text without the function name
*/
function php_errors(callable $callback): array {
	$errors = array();
	set_error_handler(function ($errno, $error) use (&$errors) {
		$errors[] = preg_replace('~^\w+\([^)]*\)( \[[^]]*])?:\s*~', '', php_error_text($error)); // the arguments can contain a password, e.g. the URL
		return true;
	}, E_WARNING | E_NOTICE);
	$callback();
	restore_error_handler();
	return $errors;
}

/** Get contents from URL
* @param resource $context
* @return array{0: string, 1: string, 2: list<string>, 3: string} [$contents, $status, $headers, $error]
*/
function get_url(string $url, $context): array {
	$errors = php_errors(function () use ($url, $context, &$return, &$headers) {
		$http_response_header = null; // assigning it avoids deprecating the predefined locally scoped variable in PHP 8.4, file_get_contents() overwrites it in older versions
		$return = file_get_contents($url, false, $context);
		$headers = (function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header);
	});
	return array(
		$return,
		(preg_match('~^HTTP/[\d.]+ (\d+)~', idx($headers, 0, ''), $match) ? $match[1] : ''),
		(array) $headers,
		($return === false ? implode("\n", $errors) : ''),
	);
}

/** Decode JSON like json_decode() but keep the text of the numbers which a float would round
* @return mixed pass a scalar to json_scalar() and the rest to json_encode_exact()
*/
function json_decode_exact(string $json) {
	// equivalent escapes of \ and " make a string "[^"]*" which doesn't exceed pcre.backtrack_limit without JIT
	$json = str_replace(array('\\\\', '\\"'), array('\\u005c', '\\u0022'), $json);
	// a number is decoded as a string beginning with U+0001, a string beginning with U+0001 gets another one
	$json = preg_replace('~"(\\\\u0001[^"]*+")|"[^"]*+"(*SKIP)(*FAIL)~', '"\\\\u0001$1', $json);
	return json_decode(preg_replace('~"[^"]*+"(*SKIP)(*FAIL)|-?\d[-+.\deE]*+~', '"\\\\u0001$0"', $json));
}

/** Get a scalar decoded by json_decode_exact(), a number as a string
* @param scalar|null $val
* @return scalar|null
*/
function json_scalar($val) {
	return (is_string($val) && substr($val, 0, 1) == "\1" ? substr($val, 1) : $val);
}

/** Encode a value decoded by json_decode_exact() with the original text of the numbers
* @param mixed $val
*/
function json_encode_exact($val, int $flags = 0): string {
	// json_encode() escapes control characters so they can temporarily replace the escapes of \ and ", see json_decode_exact()
	$json = str_replace(array('\\\\', '\\"'), array("\2", "\3"), json_encode($val, $flags));
	// the string U+0001 + "1.5" is the number 1.5, U+0001 + U+0001 + "x" is the string U+0001 + "x"
	$json = preg_replace('~"\\\\u0001(-?\d[^"\\\\]*)"|(")\\\\u0001(\\\\u0001[^"]*+")|"[^"]*+"(*SKIP)(*FAIL)~', '$1$2$3', $json);
	return str_replace(array("\2", "\3"), array('\\\\', '\\"'), $json);
}

/** Get settings stored in a cookie
* @return mixed[]
*/
function get_settings(string $cookie): array {
	parse_str($_COOKIE[$cookie], $settings);
	return $settings;
}

/** Get setting stored in a cookie
* @param mixed $default
* @return mixed
*/
function get_setting(string $key, string $cookie = "adminer_settings", $default = null) {
	return idx(get_settings($cookie), $key, $default);
}

/** Store settings to a cookie
* @param mixed[] $settings
*/
function save_settings(array $settings, string $cookie = "adminer_settings"): void {
	$value = http_build_query($settings + get_settings($cookie));
	cookie($cookie, $value);
	$_COOKIE[$cookie] = $value;
}

/** Restart stopped session */
function restart_session(): void {
	if (!ini_bool("session.use_cookies") && session_status() == PHP_SESSION_NONE) {
		session_start();
	}
}

/** Stop session if possible */
function stop_session(bool $force = false): void {
	$use_cookies = ini_bool("session.use_cookies");
	if (!$use_cookies || $force) {
		session_write_close(); // improves concurrency if a user opens several pages at once, may be restarted later
		if ($use_cookies && ini_set("session.use_cookies", '0') === false) {
			session_start();
		}
	}
}

/** Get session variable for current server
* @return mixed
*/
function &get_session(string $key) {
	return $_SESSION[$key][DRIVER][SERVER][$_GET["username"]];
}

/** Set session variable for current server
* @param mixed $val
*/
function set_session(string $key, $val): void {
	$_SESSION[$key][DRIVER][SERVER][$_GET["username"]] = $val; // used also in auth.inc.php
}

/** Get authenticated URL */
function auth_url(string $vendor, ?string $server, string $username, ?string $db = null): string {
	$uri = remove_from_uri(implode("|", array_keys(SqlDriver::$drivers))
		. "|username|ext|"
		. ($db !== null ? "db|" : "")
		. ($vendor == 'mssql' || $vendor == 'pgsql' ? "" : "ns|") // we don't have access to support() here
		. session_name())
	;
	preg_match('~([^?]*)\??(.*)~', $uri, $match);
	return "$match[1]?"
		. (sid() ? SID . "&" : "")
		. ($_GET["ext"] ? "ext=" . url_escape($_GET["ext"]) . "&" : "")
		. ($vendor != "server" || $server != "" ? url_escape($vendor) . "=" . url_escape($server) . "&" : "")
		. "username=" . url_escape($username)
		. ($db != "" ? "&db=" . url_escape($db) : "")
		. ($match[2] ? "&$match[2]" : "")
	;
}

/** Find whether it is an AJAX request */
function is_ajax(): bool {
	return ($_SERVER["HTTP_X_REQUESTED_WITH"] == "XMLHttpRequest");
}

/** Send Location header and exit
* @param ?string $location null to only set a message
* @return ($location is null ? void : never)
*/
function redirect(?string $location, ?string $message = null, int $status = 303): void {
	if ($message !== null) {
		restart_session();
		$_SESSION["messages"][preg_replace('~^[^?]*~', '', ($location !== null ? $location : $_SERVER["REQUEST_URI"]))][] = $message;
	}
	if ($location !== null) {
		if ($location == "") {
			$location = ".";
		}
		header("Location: $location", true, $status);
		exit;
	}
}

/** Execute query and redirect if successful
* @param bool $redirect
*/
function query_redirect(string $query, ?string $location, string $message, $redirect = true, bool $execute = true, bool $failed = false, string $time = ""): bool {
	if ($execute) {
		$start = microtime(true);
		$failed = !connection()->query($query);
		$time = format_time($start);
	}
	$sql = ($query ? adminer()->messageQuery($query, $time, $failed) : "");
	if ($failed) {
		adminer()->error .= adminer()->error() . $sql . script("messagesPrint();") . "<br>";
		return false;
	}
	if ($redirect) {
		redirect($location, $message . $sql);
	}
	return true;
}

class Queries {
	/** @var string[] */ static array $queries = array();
	static float $start = 0;
}

/** Remember query to print it by queries_redirect()
* @param string $query end with ';' to use DELIMITER
*/
function remember_query(string $query): void {
	if (!Queries::$start) {
		Queries::$start = microtime(true);
	}
	Queries::$queries[] = (driver()->delimiter != ';' ? $query : (preg_match('~;$~', $query) ? "DELIMITER ;;\n$query;\nDELIMITER " : $query) . ";");
}

/** Execute and remember query
* @param string $query end with ';' to use DELIMITER
* @return Result|bool
*/
function queries(string $query) {
	remember_query($query);
	return connection()->query($query);
}

/** Apply command to all array items
* @param list<string> $tables
* @param callable(string):string $escape
*/
function apply_queries(string $query, array $tables, $escape = 'Adminer\table'): bool {
	foreach ($tables as $table) {
		if (!queries("$query " . $escape($table))) {
			return false;
		}
	}
	return true;
}

/** Redirect by remembered queries
* @param bool $redirect
*/
function queries_redirect(?string $location, string $message, $redirect): bool {
	$queries = implode("\n", Queries::$queries);
	$time = format_time(Queries::$start);
	return query_redirect($queries, $location, $message, $redirect, false, !$redirect, $time);
}

/** Format elapsed time
* @param float $start output of microtime(true)
* @return string HTML code
*/
function format_time(float $start): string {
	return lang(2, max(0, microtime(true) - $start));
}

/** Get URI relative to the current directory, REQUEST_URI by default */
function relative_uri(string $uri = ''): string {
	return preg_replace_callback('~^[^?]*~', function ($match) {
		// ':' in the filename would make the relative URI look like an absolute one; not in the query string which may contain it verbatim
		return str_replace(":", "%3A", $match[0]);
	}, preg_replace('~^[^?]*/([^?]*)~', '\1', ($uri ?: $_SERVER["REQUEST_URI"])));
}

/** Remove parameter from query string */
function remove_from_uri(string $param = ""): string {
	return substr(preg_replace("~(?<=[?&])($param" . (SID ? "" : "|" . session_name()) . ")=[^&]*&~", '', relative_uri() . "&"), 0, -1);
}

/** Get contents of all files sent in one field
* @return int|list<array{string, string}>|null null if the file was not sent at all, int for error, [$filename, $content] pairs otherwise
*/
function get_files(string $name, bool $decompress = false) {
	$file = $_FILES[$name];
	if (!$file) {
		return null;
	}
	foreach ($file as $key => $val) {
		$file[$key] = (array) $val;
	}
	$return = array();
	foreach ($file["error"] as $key => $error) {
		if ($error) {
			return $error;
		}
		$filename = $file["name"][$key];
		$tmp_name = $file["tmp_name"][$key];
		$content = file_get_contents(
			$decompress && preg_match('~\.gz$~', $filename)
			? "compress.zlib://$tmp_name"
			: $tmp_name
		); //! may not be reachable because of open_basedir
		if ($decompress) {
			$start = substr($content, 0, 3);
			if (function_exists("iconv") && preg_match("~^\xFE\xFF|^\xFF\xFE~", $start)) { // not ternary operator to save memory
				$content = iconv("utf-16", "utf-8", $content);
			} elseif ($start == "\xEF\xBB\xBF") { // UTF-8 BOM
				$content = substr($content, 3);
			}
		}
		$return[] = array($filename, $content);
	}
	return $return;
}

/** Get file contents from $_FILES
* @return int|string|null null if the file was not sent at all, int for error, string otherwise
*/
function get_file(string $key, bool $decompress = false, string $delimiter = "") {
	$files = get_files($key, $decompress);
	if (!is_array($files)) {
		return $files;
	}
	$return = '';
	foreach ($files as $file) {
		$content = $file[1];
		$return .= $content;
		if ($delimiter) {
			$return .= (preg_match("($delimiter\\s*\$)", $content) ? "" : $delimiter) . "\n\n";
		}
	}
	return $return;
}

/** Determine upload error */
function upload_error(?int $error): string {
	$max_size = ($error == UPLOAD_ERR_INI_SIZE ? ini_get("upload_max_filesize") : 0); // post_max_size is checked in index.php
	return ($error ? lang(3) . ($max_size ? " " . lang(4, $max_size) : "") : lang(5));
}

/** Check whether the string is in UTF-8 */
function is_utf8(?string $val): bool {
	// don't print control chars except \t\r\n
	return (preg_match('~~u', $val) && !preg_match('~[\0-\x8\xB\xC\xE-\x1F]~', $val));
}

/** Get the number of characters in a UTF-8 string */
function utf8_length(string $val): int {
	return strlen(preg_replace('~[\x80-\xBF]~', '', $val)); // the continuation bytes of a multi-byte character
}

/** Format decimal number
* @param float|numeric-string $val
*/
function format_number($val): string {
	preg_match('~^#+([^#0]+)(?:(#+)\1)?(#*0)$~u', lang(6), $match); // CLDR pattern: separator, group repeated to the left, rightmost group
	$size = strlen($match[3]);
	$return = number_format($val, 0, ".", "");
	$return = preg_replace('~\B(?=(\d{' . (strlen($match[2]) ?: $size) . '})*\d{' . $size . '}$)~', $match[1], $return); // \B doesn't match after the sign
	return strtr($return, preg_split('~~u', lang(7), -1, PREG_SPLIT_NO_EMPTY));
}

/** Format a numeric value of table status
* @param TableStatus $table_status
* @return string HTML code
*/
function format_status(array $table_status, string $key): string {
	$val = idx($table_status, $key, '?'); // "?" if the value is not known yet, null if it doesn't apply to the table
	if (!is_numeric($val)) {
		return h($val);
	}
	if ($val < 0) {
		return '?'; // PostgreSQL returns -1 for a table which was never analyzed
	}
	// these engines estimate the number of rows, even 0 can be reported for a non-empty table
	$approximate = ($key == "Rows" && (JUSH == "sqlite" || $table_status["Engine"] == (JUSH == "pgsql" ? "table" : "InnoDB")));
	$val = in_array($key, array("Data_length", "Index_length", "Data_free")) ? adminer()->formatSizeValue($val) : format_number($val);
	return ($approximate ? "~ " : "") . $val;
}

/** Generate friendly URL */
function friendly_url(string $val): string {
	// used for blobs and export
	return preg_replace('~\W~i', '-', $val);
}

/** Get status of a single table and fall back to name on error
* @return TableStatus one element from table_status()
*/
function table_status1(string $table, bool $fast = false): array {
	$return = table_status($table, $fast);
	return ($return ? reset($return) : array("Name" => $table));
}

/** Find out foreign keys for each column
* @return list<ForeignKey>[] [$col => []]
*/
function column_foreign_keys(string $table): array {
	$return = array();
	foreach (adminer()->foreignKeys($table) as $foreign_key) {
		foreach ($foreign_key["source"] as $val) {
			$return[$val][] = $foreign_key;
		}
	}
	return $return;
}

/** Compute fields() from $_POST edit data in drivers without a schema
* @return Field[] same as fields()
*/
function fields_from_edit(): array {
	$return = array();
	foreach ((array) $_POST["field_keys"] as $key => $val) {
		if ($val != "") {
			$val = bracket_escape($val);
			$_POST["function"][$val] = $_POST["field_funs"][$key];
			$_POST["fields"][$val] = $_POST["field_vals"][$key];
		}
	}
	foreach ((array) $_POST["fields"] as $key => $val) {
		$name = bracket_escape($key, true); // true - back
		$return[$name] = array(
			"field" => $name,
			"full_type" => "",
			"type" => "",
			"privileges" => array("insert" => 1, "update" => 1, "where" => 1, "order" => 1),
			"null" => true,
			"auto_increment" => ($name == driver()->primary),
		);
	}
	return $return;
}

/** Send headers for export
* @return string extension
*/
function dump_headers(string $identifier, bool $multi_table = false): string {
	$return = adminer()->dumpHeaders($identifier, $multi_table);
	$output = $_POST["output"];
	if ($output != "text" || $return == "tar") { // the browser can't display a TAR archive, without the header it would save it as download.tar
		$compression = ($output != "text" && $output != "file" && preg_match('~^[0-9a-z]+$~', $output) ? ".$output" : "");
		header("Content-Disposition: attachment; filename=" . adminer()->dumpFilename($identifier) . ".$return$compression");
	}
	session_write_close();
	if (!ob_get_level()) {
		ob_start(null, 4096);
	}
	ob_flush();
	flush();
	return $return;
}

/** Print CSV row
* @param string[] $row
*/
function dump_csv(array $row): void {
	$tsv = $_POST["format"] == "tsv";
	foreach ($row as $key => $val) {
		if (preg_match('~["\n]|^0[^.]|\.\d*0$|' . ($tsv ? '\t' : '[,;]|^$') . '~', $val)) {
			$row[$key] = '"' . str_replace('"', '""', $val) . '"';
		}
	}
	echo implode(($_POST["format"] == "csv" ? "," : ($tsv ? "\t" : ";")), $row) . "\r\n";
}

/** Split CSV data to rows and values
* @return list<list<string>> values as they are in the file, quoted values keep the quotes
*/
function parse_csv(string $csv, string $separator): array {
	$return = array();
	preg_match_all('~(?>"[^"]*"|[^"\r\n]+)+~', $csv, $matches); // a quoted value can contain a newline
	foreach ($matches[0] as $row) {
		preg_match_all("~((?>\"[^\"]*\")+|[^$separator]*)$separator~", $row . $separator, $matches2);
		$return[] = $matches2[1];
	}
	return $return;
}

/** Get value of a CSV field */
function csv_value(string $val): string {
	return (preg_match('~^".*"$~s', $val) ? idf_unescape($val) : $val);
}

/** Apply SQL function
* @param string $column escaped column identifier
*/
function apply_sql_function(?string $function, string $column): string {
	return ($function ? ($function == "unixepoch" ? "DATETIME($column, '$function')" : ($function == "count distinct" ? "COUNT(DISTINCT " : strtoupper("$function(")) . "$column)") : $column);
}

/** Get path of the temporary directory */
function get_temp_dir(): string {
	return ini_get("upload_tmp_dir") ?: sys_get_temp_dir(); // session_save_path() may contain other storage path
}

/** Open and exclusively lock a file
* @return resource|void null for error
*/
function file_open_lock(string $filename) {
	if (is_link($filename)) {
		return; // https://cwe.mitre.org/data/definitions/61.html
	}
	$fp = @fopen($filename, "c+"); // @ - may not be writable
	if (!$fp) {
		return;
	}
	@chmod($filename, 0660); // @ - may not be permitted
	if (!flock($fp, LOCK_EX)) {
		fclose($fp);
		return;
	}
	return $fp;
}

/** Write and unlock a file
* @param resource $fp
*/
function file_write_unlock($fp, string $data): void {
	rewind($fp);
	fwrite($fp, $data);
	ftruncate($fp, strlen($data));
	file_unlock($fp);
}

/** Unlock and close a file
* @param resource $fp
*/
function file_unlock($fp): void {
	flock($fp, LOCK_UN);
	fclose($fp);
}

/** Get first element of an array
* @param mixed[] $array
* @return mixed false if not found
*/
function first(array $array) {
	// reset(f()) triggers a notice
	return reset($array);
}

/** Read password from file adminer.key in temporary directory or create one
* @return string '' if the file can not be created
*/
function password_file(bool $create): string {
	$filename = get_temp_dir() . "/adminer.key";
	if (!$create && !file_exists($filename)) {
		return '';
	}
	$fp = file_open_lock($filename);
	if (!$fp) {
		return '';
	}
	$return = stream_get_contents($fp);
	if (!$return) {
		$return = rand_string();
		file_write_unlock($fp, $return);
	} else {
		file_unlock($fp);
	}
	return $return;
}

/** Get a random string
* @return string 32 hexadecimal characters
*/
function rand_string(): string {
	return (function_exists('random_bytes') ? bin2hex(random_bytes(16)) : md5(uniqid(strval(mt_rand()), true)));
}

/** Format value to use in select
* @param string|string[]|list<string[]> $val
* @param array{type: string, full_type?: string} $field
* @param ?numeric-string $text_length
* @param list<string> $patterns regular expressions to highlight
* @return string HTML
*/
function select_value($val, string $link, array $field, ?string $text_length, array $patterns = array()): string {
	if (is_array($val)) {
		$return = "";
		if (array_filter($val, 'is_array') == array_values($val)) { // list of arrays
			$keys = array();
			foreach ($val as $v) {
				$keys += array_fill_keys(array_keys($v), null);
			}
			foreach (array_keys($keys) as $k) {
				$return .= "<th>" . h($k);
			}
			foreach ($val as $v) {
				$return .= "<tr>";
				foreach (array_merge($keys, $v) as $v2) {
					$return .= "<td>" . select_value($v2, $link, $field, $text_length, $patterns);
				}
			}
		} else {
			foreach ($val as $k => $v) {
				$return .= "<tr>"
					. ($val != array_values($val) ? "<th>" . h($k) : "")
					. "<td>" . select_value($v, $link, $field, $text_length, $patterns)
				;
			}
		}
		return "<table>$return</table>";
	}
	if (!$link) {
		$link = adminer()->selectLink($val, $field);
	}
	if ($link === null) {
		if (is_mail($val)) {
			$link = "mailto:$val";
		}
		if (is_url($val)) {
			$link = $val; // IE 11 and all modern browsers hide referrer
		}
	}
	$val = driver()->value($val, $field);
	$return = adminer()->editVal($val, $field);
	if ($return !== null) {
		if (!is_utf8($return)) {
			$return = "\0"; // htmlspecialchars of binary data returns an empty string
		} elseif ($text_length != "" && is_shortable($field)) {
			// usage of LEFT() would reduce traffic but complicate query - expected average speedup: .001 s VS .01 s on local network
			$return = shorten_utf8($return, max(0, +$text_length), "", $patterns);
		} else {
			$return = highlight_matches($return, $patterns);
		}
	}
	return adminer()->selectVal($return, $link, $field, $val);
}

/** Check whether the field type is blob or equivalent
* @param array{type: string} $field
*/
function is_blob(array $field): bool {
	return preg_match('~blob|bytea|raw|file' . (JUSH == "mssql" ? '|binary|image' : '') . '~', $field["type"])
		&& !in_array($field["type"], idx(driver()->structuredTypes(), lang(0), array()));
}

/** Check whether the field is an identity column which the database doesn't allow to update
* @param Field $field
*/
function is_identity_always(array $field): bool {
	return $field["auto_increment"] && (JUSH == "mssql" || $field["default"] == "GENERATED ALWAYS AS IDENTITY");
}

/** Check whether the string is e-mail address */
function is_mail(?string $email): bool {
	$atom = '[-a-z0-9!#$%&\'*+/=?^_`{|}~]'; // characters of local-name
	$domain = '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])'; // one domain component
	$pattern = "$atom+(\\.$atom+)*@($domain?\\.)+$domain";
	return is_string($email) && preg_match("(^$pattern(,\\s*$pattern)*\$)i", $email);
}

/** Check whether the string is URL address */
function is_url(?string $string): bool {
	$domain = '[a-z0-9]([-a-z0-9]{0,61}[a-z0-9])'; // one domain component //! IDN
	return preg_match("~^((https?):)?//($domain?\\.)+$domain(:\\d+)?(/\\S*)?(\\?\\S*)?(#\\S*)?\$~iD", $string); //! restrict path, query and fragment characters
}

/** Check whether the string is an IPv6 address */
function is_ipv6(string $address): bool {
	$group = '[\da-f]{1,4}';
	$ipv4 = '\d{1,3}(\.\d{1,3}){3}'; // the last group can be written as IPv4
	// some too long compressed forms are accepted, the point is to reject an address which a client could split to a host and a port
	return preg_match("~^(($group:){7}$group|($group:){6}$ipv4|(($group:)*$group)?::(($group:)*($group|$ipv4))?)$~iD", $address);
}

/** Check if field should be shortened
* @param array{type: string} $field
*/
function is_shortable(array $field): bool {
	return !preg_match('~' . number_type() . '|date|time|year~', $field["type"]);
}

/** Get the host to be used in a URL, an IPv6 address is put in brackets */
function url_host(string $host): string {
	return (strpos($host, ":") !== false ? "[$host]" : $host);
}

/** Fill the missing parts of a server name
* @param array<string, ?string> $parts
* @return Server
*/
function server_parts(array $parts): array {
	return array(
		"scheme" => (string) $parts["scheme"],
		"host" => (string) $parts["host"],
		"port" => (string) $parts["port"],
		"socket" => (string) $parts["socket"],
		"path" => (string) $parts["path"],
	);
}

/** Split server into scheme, host, port, socket and path
* @return Server|null null for an invalid server
*/
function parse_server(string $server): ?array {
	if ($server == "") {
		return server_parts(array());
	}
	if ($server[0] == ":" && !is_ipv6($server)) { // :3307 | :/tmp/mysql.sock
		$rest = substr($server, 1);
		if (preg_match('~^\d+$~D', $rest)) {
			return server_parts(array("port" => $rest));
		}
		return (preg_match('~^/[-\w.:/]*$~D', $rest) ? server_parts(array("socket" => $rest)) : null); // the socket can contain : e.g. /cloudsql/project:region:instance
	}
	$scheme = "";
	if (preg_match('~^([-+.\w]+)://~', $server, $match)) {
		$scheme = strtolower($match[1]);
		$server = substr($server, strlen($match[0]));
	}
	if (preg_match('~^\[(.+)](:(\d+))?(/[-\w./]*)?$~D', $server, $match)) { // [IPv6]
		return (is_ipv6($match[1])
			? server_parts(array("scheme" => $scheme, "host" => $match[1], "port" => $match[3], "path" => $match[4]))
			: null
		);
	}
	if (is_ipv6($server)) { // ::1 | ssl://::1
		return server_parts(array("scheme" => $scheme, "host" => $server));
	}
	if (preg_match('~^(/[-\w./]*)(:(\d+))?$~D', $server, $match)) { // /tmp - PostgreSQL socket directory
		return server_parts(array("scheme" => $scheme, "host" => $match[1], "port" => $match[3]));
	}
	return (preg_match('~^([-\w.]*)(:(\d+))?(/[-\w./]*)?$~D', $server, $match) // host:port/path
		? server_parts(array("scheme" => $scheme, "host" => $match[1], "port" => $match[3], "path" => $match[4]))
		: null
	);
}

/** Get query to compute number of found rows
* @param list<string> $where
* @param list<string> $group
*/
function count_rows(string $table, array $where, bool $is_group, array $group): string {
	$query = " FROM " . table($table) . ($where ? " WHERE " . implode(" AND ", $where) : "");
	return ($is_group && (JUSH == "sql" || count($group) == 1)
		? "SELECT COUNT(DISTINCT " . implode(", ", $group) . ")$query"
		: "SELECT COUNT(*)" . ($is_group ? " FROM (SELECT 1$query GROUP BY " . implode(", ", $group) . ") x" : $query)
	);
}

/** Run query with the execution time limited by the driver if it supports it
* @return string[]
*/
function slow_query(string $query): array {
	$slow_query = driver()->slowQuery($query, adminer()->queryTimeout());
	ob_flush();
	flush();
	return @get_key_vals(($slow_query ?: $query), null, false); // @ - may time out
}

/** Generate BREACH resistant CSRF token */
function get_token(): string {
	$rand = rand_string();
	return bin2hex($rand ^ "$_SESSION[token]") . ":$rand"; // string ^ null or int is a TypeError, verify_token() rejects such tokens
}

/** Verify if supplied CSRF token is valid */
function verify_token(): bool {
	list($token, $rand) = explode(":", $_POST["token"]);
	$secret = $_SESSION["token"]; // not set before login, an integer in sessions from Adminer 6.3.0 and older
	// string ^ string is as long as the shorter operand, a short $rand would compare only a part of the secret
	return is_string($secret) && strlen($rand) == strlen($secret) && bin2hex($rand ^ $secret) === $token && in_array($_SERVER["HTTP_SEC_FETCH_SITE"], array("", "same-origin"));
}

?>
<?php
/** Get characters used in compressed string */
function compress_alphabet(): string {
	// this doesn't need escaping in single-quoted PHP string and survives stripping trailing whitespace
	return strtr(implode(range('"', '~')), "'\\", "!\n");
}

// used in compiled version
function decompress_string(string $string, string $dictionary = ""): string {
	// convert string to bytes; 2 chars from a 93-symbol alphabet hold 13 bits
	$alphabet = array_flip(str_split(compress_alphabet()));
	$length = strlen($string);
	$valid = ($length ? 13 * ($length - 1) / 2 - $alphabet[$string[0]] : 0); // number of data bits; first char stores the count of padding bits
	$binary = "";
	$rest = 0;
	$rest_length = 0;
	for ($i=1; $i < $length; $i += 2) {
		$rest = ($rest << 13) + $alphabet[$string[$i]] * 93 + $alphabet[$string[$i + 1]];
		$rest_length += 13;
		while ($rest_length >= 8 && $valid >= 8) {
			$rest_length -= 8;
			$valid -= 8;
			$binary .= chr($rest >> $rest_length);
			$rest &= (1 << $rest_length) - 1;
		}
	}
	if ($binary == "") {
		return "";
	}
	if ($dictionary != "" && function_exists('inflate_init')) { // gzinflate() doesn't accept a dictionary, inflate_init() is available since PHP 7
		return inflate_add(inflate_init(ZLIB_ENCODING_RAW, array('dictionary' => $dictionary)), $binary, ZLIB_FINISH);
	}
	return ($dictionary == "" && function_exists('gzinflate') ? gzinflate($binary) : inflate($binary, $dictionary));
}

/** Decompress a raw deflate stream (RFC 1951) */
function inflate(string $binary, string $dictionary = ""): string {
	// used when the zlib extension is missing
	$length_bases = array(3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 15, 17, 19, 23, 27, 31, 35, 43, 51, 59, 67, 83, 99, 115, 131, 163, 195, 227, 258);
	$length_extras = array(0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1, 2, 2, 2, 2, 3, 3, 3, 3, 4, 4, 4, 4, 5, 5, 5, 5, 0);
	$dist_bases = array(1, 2, 3, 4, 5, 7, 9, 13, 17, 25, 33, 49, 65, 97, 129, 193, 257, 385, 513, 769, 1025, 1537, 2049, 3073, 4097, 6145, 8193, 12289, 16385, 24577);
	$dist_extras = array(0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 6, 7, 7, 8, 8, 9, 9, 10, 10, 11, 11, 12, 12, 13, 13);
	$return = $dictionary; // a preset dictionary is a pre-filled sliding window, distances are counted from the end of $return
	$pos = 0;
	do {
		$final = inflate_bits($binary, $pos, 1);
		$type = inflate_bits($binary, $pos, 2);
		if (!$type) { // uncompressed block
			$pos = ($pos + 7) & ~7; // skip to a byte boundary
			$length = inflate_bits($binary, $pos, 16);
			$pos += 16; // one's complement of the length
			$return .= substr($binary, $pos >> 3, $length);
			$pos += $length << 3;
		} else {
			if ($type == 1) { // fixed Huffman codes
				$lit_lengths = array_merge(array_fill(0, 144, 8), array_fill(0, 112, 9), array_fill(0, 24, 7), array_fill(0, 8, 8));
				$dist_lengths = array_fill(0, 30, 5);
			} else { // dynamic Huffman codes
				$lit_count = inflate_bits($binary, $pos, 5) + 257;
				$dist_count = inflate_bits($binary, $pos, 5) + 1;
				$order = array(16, 17, 18, 0, 8, 7, 9, 6, 10, 5, 11, 4, 12, 3, 13, 2, 14, 1, 15);
				$meta_lengths = array_fill(0, 19, 0);
				$meta_count = inflate_bits($binary, $pos, 4) + 4;
				for ($i = 0; $i < $meta_count; $i++) {
					$meta_lengths[$order[$i]] = inflate_bits($binary, $pos, 3);
				}
				$meta_table = inflate_table($meta_lengths);
				$lengths = array();
				while (count($lengths) < $lit_count + $dist_count) {
					$symbol = inflate_symbol($binary, $pos, $meta_table);
					if ($symbol == 16) {
						$lengths = array_merge($lengths, array_fill(0, inflate_bits($binary, $pos, 2) + 3, end($lengths)));
					} elseif ($symbol == 17) {
						$lengths = array_merge($lengths, array_fill(0, inflate_bits($binary, $pos, 3) + 3, 0));
					} elseif ($symbol == 18) {
						$lengths = array_merge($lengths, array_fill(0, inflate_bits($binary, $pos, 7) + 11, 0));
					} else {
						$lengths[] = $symbol;
					}
				}
				$lit_lengths = array_slice($lengths, 0, $lit_count);
				$dist_lengths = array_slice($lengths, $lit_count);
			}
			$lit_table = inflate_table($lit_lengths);
			$dist_table = inflate_table($dist_lengths);
			while (($symbol = inflate_symbol($binary, $pos, $lit_table)) != 256) {
				if ($symbol < 256) {
					$return .= chr($symbol);
				} else {
					$length = $length_bases[$symbol - 257] + inflate_bits($binary, $pos, $length_extras[$symbol - 257]);
					$dist_symbol = inflate_symbol($binary, $pos, $dist_table);
					$offset = strlen($return) - $dist_bases[$dist_symbol] - inflate_bits($binary, $pos, $dist_extras[$dist_symbol]);
					for ($i = 0; $i < $length; $i++) { // the copied area can overlap with the produced area
						$return .= $return[$offset + $i];
					}
				}
			}
		}
	} while (!$final);
	return ($dictionary == "" ? $return : substr($return, strlen($dictionary)));
}

/** Read the given number of bits, least significant first, and advance the bit position */
function inflate_bits(string $binary, int &$pos, int $count): int {
	$return = 0;
	for ($i = 0; $i < $count; $i++) {
		$return += ((ord($binary[$pos >> 3]) >> ($pos & 7)) & 1) << $i;
		$pos++;
	}
	return $return;
}

/** Create a canonical Huffman decoding table
* @param int[] $lengths code lengths indexed by symbol
* @return int[][] symbols indexed by code length and code
*/
function inflate_table(array $lengths): array {
	$table = array();
	$code = 0;
	for ($bits = 1; $bits <= max($lengths); $bits++) {
		foreach ($lengths as $symbol => $length) {
			if ($length == $bits) {
				$table[$bits][$code] = $symbol;
				$code++;
			}
		}
		$code <<= 1;
	}
	return $table;
}

/** Read one Huffman-coded symbol and advance the bit position
* @param int[][] $table
*/
function inflate_symbol(string $binary, int &$pos, array $table): int {
	$code = 0;
	$bits = 0;
	do {
		$code = ($code << 1) + inflate_bits($binary, $pos, 1);
		$bits++;
	} while (!isset($table[$bits][$code]));
	return $table[$bits][$code];
}

?>
<?php
/** Return <script> element */
function script(string $source, string $trailing = "\n"): string {
	return "<script" . nonce() . ">$source</script>$trailing";
}

/** Return <script src> element */
function script_src(string $url, bool $defer = false): string {
	return "<script src='" . h($url) . "'" . nonce() . ($defer ? " defer" : "") . "></script>\n";
}

/** Get a nonce="" attribute with CSP nonce */
function nonce(): string {
	return ' nonce="' . get_nonce() . '"';
}

/** Get an attribute registering a JS event handler
* @param string $event event name without "on"
* @param string $handler name of a JavaScript function defined by Adminer or by a plugin
* @param mixed $arg argument passed to the handler before the event object
* @return string HTML attribute including the leading space
*/
function on(string $event, string $handler, $arg = null): string {
	$args = array();
	foreach (array_slice(func_get_args(), 2) as $val) { // not ...$args - variadics are available since PHP 5.6
		$args[] = json_encode($val, JSON_UNESCAPED_UNICODE);
	}
	return " data-on$event='" . str_replace( // h() would escape " to &quot; but the value is printed in a single-quoted attribute so only ' matters
		array('&', '<', "'"),
		array('&amp;', '&lt;', '&#039;'),
		"$handler(" . implode(", ", $args) . ")"
	) . "'";
}

/** Get <input type="hidden">
* @param string|int $value
* @return string HTML
*/
function input_hidden(string $name, $value = ""): string {
	return "<input type='hidden' name='" . h($name) . "' value='" . h($value) . "'>\n";
}

/** Get CSRF <input type="hidden" name="token">
* @return string HTML
*/
function input_token(): string {
	return input_hidden("token", get_token());
}

/** Get a target="_blank" attribute */
function target_blank(): string {
	return ' target="_blank" rel="noreferrer noopener"';
}

/** Escape for HTML */
function h(?string $string): string {
	return str_replace( // this is 50× faster than htmlspecialchars()
		array('&', '<', '"', "'", "\0"),
		array('&amp;', '&lt;', '&quot;', '&#039;', '&#0;'),
		$string
	);
}

/** Convert \n to <br> */
function nl_br(string $string): string {
	return str_replace("\n", "<br>", $string); // nl2br() uses XHTML by default
}

/** Generate HTML checkbox
* @param string|int $value
* @param string $attrs additional attributes, e.g. an event handler from on()
* @param string $class class of the label, of the input if there's no label
*/
function checkbox(string $name, $value, ?bool $checked, string $label = "", string $attrs = "", string $class = "", string $labelled_by = ""): string {
	$return = "<input type='checkbox' name='" . h($name) . "' value='" . h($value) . "'"
		. ($checked ? " checked" : "")
		. ($label == "" && $class ? " class='$class'" : "")
		. ($labelled_by ? " aria-labelledby='$labelled_by'" : "")
		. $attrs
		. ">"
	;
	return ($label != "" ? "<label" . ($class ? " class='$class'" : "") . ">$return" . h($label) . "</label>" : $return);
}

/** Generate list of HTML options
* @param string[]|string[][] $options array of strings or arrays (creates optgroup)
* @param mixed $selected
* @param bool $use_keys always use array keys for value="", otherwise only string keys are used
*/
function optionlist($options, $selected = null, bool $use_keys = false): string {
	$return = "";
	foreach ($options as $k => $v) {
		$opts = array($k => $v);
		if (is_array($v)) {
			$return .= '<optgroup label="' . h($k) . '">';
			$opts = $v;
		}
		foreach ($opts as $key => $val) {
			$return .= '<option'
				. ($use_keys || is_string($key) ? ' value="' . h($key) . '"' : '')
				. ($selected !== null && ($use_keys || is_string($key) ? (string) $key : $val) === $selected ? ' selected' : '')
				. '>' . h($val)
			;
		}
		if (is_array($v)) {
			$return .= '</optgroup>';
		}
	}
	return $return;
}

/** Move system databases or schemas to an optgroup
* @param list<string> $names
* @return array<string|list<string>>
*/
function group_system(array $names, bool $schemas = false): array {
	$return = array();
	$system = array();
	foreach ($names as $name) {
		if ($schemas ? driver()->isSystem(DB, $name) : driver()->isSystem($name)) {
			$system[] = $name;
		} else {
			$return[] = $name;
		}
	}
	if ($system) {
		$return[lang(8, '')] = $system; // %s only distinguishes the key from 'System' in the login form
	}
	return $return;
}

/** Generate HTML <select>
* @param string[]|string[][] $options
*/
function html_select(string $name, array $options, ?string $value = "", string $attrs = "", string $labelled_by = ""): string {
	static $label = 0;
	$label_option = "";
	if (!$labelled_by && substr($options[""], 0, 1) == "(") {
		$label++;
		$labelled_by = "label-$label";
		$label_option = "<option value='' id='$labelled_by'>" . h($options[""]);
		unset($options[""]);
	}
	return "<select name='" . h($name) . "'"
		. ($labelled_by ? " aria-labelledby='$labelled_by'" : "")
		. "$attrs>" . $label_option . optionlist($options, $value) . "</select>"
	;
}

/** Generate HTML radio list
* @param string[] $options
*/
function html_radios(string $name, array $options, ?string $value = "", string $separator = ""): string {
	$return = "";
	foreach ($options as $key => $val) {
		$return .= "<label><input type='radio' name='" . h($name) . "' value='" . h($key) . "'" . ($key == $value ? " checked" : "") . ">" . h($val) . "</label>$separator";
	}
	return $return;
}

/** Get an attribute asking for confirmation before submit */
function confirm(string $message = ""): string {
	return on('click', 'confirmClick', $message ?: lang(9));
}

/** Print header for hidden fieldset (close by </div></fieldset>)
* @param bool $visible
*/
function print_fieldset(string $id, string $legend, $visible = false): void {
	echo "<fieldset><legend id='legend-$id'>";
	echo "<a href='#fieldset-$id' class='toggle'>$legend</a>";
	echo "</legend>";
	echo "<div id='fieldset-$id'" . ($visible ? "" : " class='hidden'") . ">\n";
}

/** Return class='active' if $bold is true */
function bold(bool $bold, string $class = ""): string {
	return ($bold ? " class='active $class'" : ($class ? " class='$class'" : ""));
}

/** Escape string for JavaScript apostrophes */
function js_escape(string $string): string {
	// the HTML parser doesn't understand JS escaping so < must not stay in the string at all,
	// otherwise <!-- would start the script data escaped state and the following </script> wouldn't end the element
	return str_replace("<", "\\x3C", addcslashes($string, "\r\n'\\"));
}

/** Escape string to use inside a JavaScript regular expression literal
*/
function js_escape_re(string $string): string {
	return addcslashes(preg_quote($string, "/"), "\r\n"); // preg_quote() escapes also < ! - so the HTML parser doesn't see <!-- or </script>
}

/** Get URL of a page in select
* @param int $page 0-based page number
* @uses $_GET["next"] cursor of the following page in drivers with support("cursor")
*/
function pagination_href(int $page): string {
	// the first page restarts the iteration so it doesn't use the cursor
	return remove_from_uri("page|next") . ($page ? "&page=$page" . ($_GET["next"] != "" ? "&next=" . url_escape($_GET["next"]) : "") : "");
}

/** Generate page number for pagination */
function pagination(int $page, ?int $current): string {
	return " " . ($page == $current
		? ($page ? "<b>" . ($page + 1) . "</b>" : $page + 1) // the first page is not highlighted
		: '<a href="' . h(pagination_href($page)) . '">' . ($page + 1) . "</a>"
	);
}

/** Print hidden fields
* @param mixed[] $process
* @param list<string> $ignore
*/
function hidden_fields(array $process, array $ignore = array(), string $prefix = ''): bool {
	$return = false;
	foreach ($process as $key => $val) {
		if (!in_array($key, $ignore)) {
			if (is_array($val)) {
				hidden_fields($val, array(), $key);
			} else {
				$return = true;
				echo input_hidden(($prefix ? $prefix . "[$key]" : $key), $val);
			}
		}
	}
	return $return;
}

/** Print hidden fields for GET forms */
function hidden_fields_get(): void {
	echo (sid() ? input_hidden(session_name(), session_id()) : '');
	echo ($_GET["ext"] ? input_hidden("ext", $_GET["ext"]) : "");
	echo (isset($_GET[DRIVER]) ? input_hidden(DRIVER, SERVER) : ""); // no parameter means the default driver at the default server
	echo input_hidden("username", $_GET["username"]);
}

/** Get an attribute displaying the progress of the file upload
* @param string $upload_progress set to the key which the form must send in a field named by session.upload_progress.name before the file field, "" if the progress is not available
*/
function on_upload_progress(&$upload_progress): string {
	$upload_progress = (ini_bool("session.upload_progress.enabled") && ini_get("session.upload_progress.name") ? rand_string() : "");
	// PHP stores the progress in a session named by php.ini so uploadProgress() creates its cookie
	return ($upload_progress ? on('submit', 'uploadProgress', ME . "upload=$upload_progress", SESSION_NAME . "=$upload_progress") : "");
}

/** Get <input type='file'>
* @param string $attrs attributes including the leading space
* @param string $rest HTML printed after the input, dropped together with it if the uploads are disabled
*/
function file_input(string $attrs, string $rest = ""): string {
	$max_file_uploads = "max_file_uploads";
	$max_file_uploads_value = ini_get($max_file_uploads);
	$max_size = "upload_max_filesize";
	$max_size_bytes = ini_bytes($max_size);
	// post_max_size is for all form fields together but the file is usually by far the biggest one
	$post_max_size = ini_bytes("post_max_size");
	if ($post_max_size && $post_max_size < $max_size_bytes) { // 0 means unlimited
		$max_size = "post_max_size";
		$max_size_bytes = $post_max_size;
	}
	$max_size_value = ini_get($max_size);
	return (ini_bool("file_uploads")
		? "<input type='file'$attrs" . on(
			'change',
			'fileChange',
			(int) $max_file_uploads_value,
			lang(10, "$max_file_uploads = $max_file_uploads_value"),
			$max_size_bytes,
			lang(10, "$max_size = $max_size_value")
		) . ">$rest"
		: lang(11)
	);
}

/** Print enum or set input field
* @param 'radio'|'checkbox' $type
* @param Field $field
* @param string|string[]|false|null $value false means original value
*/
function enum_input(string $type, string $attrs, array $field, $value, string $empty = ""): string {
	preg_match_all("~" . driver()->enumLength . "~", $field["length"], $matches);
	$prefix = ($field["type"] == "enum" ? "val-" : "");
	$checked = (is_array($value) ? in_array("null", $value) : $value === null);
	$return = ($field["null"] && $prefix ? "<label><input type='$type'$attrs value='null'" . ($checked ? " checked" : "") . "><i>$empty</i></label>" : "");
	foreach ($matches[0] as $val) {
		$val = stripcslashes(idf_unescape($val));
		$checked = (is_array($value) ? in_array($prefix . $val, $value) : $value === $val);
		$return .= " <label><input type='$type'$attrs value='" . h($prefix . $val) . "'" . ($checked ? ' checked' : '') . '>' . h(adminer()->editVal($val, $field)) . '</label>';
	}
	return $return;
}

/** Print edit input field
* @param Field|RoutineField $field
* @param mixed $value
* @param string $labelled_by id of the element with the field name
*/
function input(array $field, $value, ?string $function, ?bool $autofocus = false, ?bool $update = false, string $labelled_by = ""): void {
	$name = h(bracket_escape($field["field"]));
	echo "<td class='function'>";
	$enums = driver()->enumLength($field);
	if ($enums) {
		$field["type"] = "enum";
		$field["length"] = $enums;
	}
	$options = ($field["type"] == "enum" || $field["type"] == "set"); // the value is an array of the selected options
	if (is_array($value) && !$function && !$options) {
		$function = "json";
	}
	$json = ($function == "json" || preg_match('~^jsonb?$~', $field["full_type"]));
	// don't re-format the string sent by the user, it would discard the invalid value when re-printing the form after an error
	if ($json && $value != '' && (JUSH != "pgsql" || $field["type"] != "json") && (is_array($value) || !$_POST["save"])) {
		$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		$value = (is_array($value) ? json_encode($value, $flags) : json_encode_exact(json_decode_exact($value), $flags)); // json_decode() would round e.g. big integers
	}
	$reset = ($update && is_identity_always($field));
	if ($reset && !$_POST["save"]) {
		$function = null;
	}
	// the form from Select can affect more rows so it must be possible to keep the original value of each of them
	$functions = (isset($_GET["select"]) || $reset ? array("orig" => lang(12)) : array()) + adminer()->editFunctions($field);
	$attrs = " name='fields[$name]" . ($options ? "[]" : "") . "'" . ($autofocus ? " autofocus" : "");
	$labelled = ($labelled_by ? " aria-labelledby='$labelled_by'" : "");
	if (!$options) { // the options of enum and set are labelled by their values
		$attrs .= $labelled;
	}
	echo driver()->unconvertFunction($field) . " ";
	$table = $_GET["edit"] ?: $_GET["select"]; // $_GET["edit"] is not set when re-printing the form after a failed save from Select
	if ($field["type"] == "enum") {
		echo h($functions[""]) . "<td>" . adminer()->editInput($table, $field, $attrs, $value);
	} else {
		$has_function = (in_array($function, $functions) || isset($functions[$function]));
		// skip 'original'
		$first = 0;
		foreach ($functions as $key => $val) {
			if ($key === "" || !$val) {
				break;
			}
			$first++;
		}
		echo (count($functions) > 1
			? "<select name='function[$name]'$labelled" . on('change', 'functionChange') . on_help_value('^SQL$') . ">"
				. optionlist($functions, $function === null || $has_function ? $function : "") . "</select>"
			: h(reset($functions))
		) . "<td" . ($first && count($functions) > 1 ? on('input', 'skipOriginal', $first) : "") . ">";
		$input = adminer()->editInput($table, $field, $attrs, $value); // usage in call is without a table
		if ($input != "") {
			echo $input;
		} elseif (preg_match('~bool~', $field["type"])) {
			echo "<input type='hidden'$attrs value='0'>"
				. "<input type='checkbox'" . (preg_match('~^(1|t|true|y|yes|on)$~i', $value) ? " checked" : "") . "$attrs value='1'>";
		} elseif ($field["type"] == "set") {
			echo enum_input("checkbox", $attrs, $field, (is_string($value) ? explode(",", $value) : $value));
		} elseif (is_blob($field) && ini_bool("file_uploads")) {
			echo "<input type='file' name='fields-$name'$labelled>";
		} elseif ($json) {
			echo "<textarea$attrs cols='50' rows='12' class='jush-json'>\n" . h($value) . '</textarea>'; // \n to preserve the leading newline
		} elseif (($text = preg_match('~text|lob|memo~i', $field["type"])) || preg_match("~\n~", $value)) {
			if ($text && JUSH != "sqlite") {
				$attrs .= " cols='50' rows='12'";
			} else {
				$rows = min(12, substr_count($value, "\n") + 1);
				$attrs .= " cols='30' rows='$rows'";
			}
			echo "<textarea$attrs>\n" . h($value) . '</textarea>'; // \n to preserve the leading newline
		} else {
			$types = driver()->types();
			$type_length = $types[$field["type"]];
			$array = preg_match('~\[]~', $field["full_type"]);
			if ($array) {
				$maxlength = 0; // an array value is not limited by the length of its elements
			} elseif (preg_match('~date|time|year~', $field["type"])) {
				// the length of a temporal type is the number of fractional seconds digits, not of characters
				$precision = ($field["length"] == "" && JUSH == "pgsql" ? 6 : $field["length"]); // PostgreSQL stores microseconds by default
				$fraction = (preg_match('~time~', $field["type"]) && preg_match('~^[1-9]\d*$~', $precision) ? $precision + 1 : 0); // 1 - decimal point
				$maxlength = ($type_length ? $type_length + $fraction : 0);
			} elseif (!preg_match('~int|vector~', $field["type"]) && preg_match('~^(\d+)(,(\d+))?$~', $field["length"], $match)) { // int(3) and vector(3) don't limit the length of the value
				$maxlength = (preg_match("~binary~", $field["type"]) ? 2 : 1) * $match[1] + ($match[3] ? 1 : 0) + ($match[2] && !$field["unsigned"] ? 1 : 0);
			} else {
				$maxlength = ($type_length ? $type_length + ($field["unsigned"] ? 0 : 1) : 0); // 1 - minus sign
			}
			// type='date' and type='time' display localized value which may be confusing, type='datetime' uses 'T' as date and time separator
			echo "<input"
				. ((!$has_function || $function === "") && preg_match('~^' . int_type() . '$~', $field["type"]) && !$array ? " type='number'" : "")
				. " value='" . h($value) . "'" . ($maxlength ? " data-maxlength='$maxlength'" : "")
				. (preg_match('~char|binary~', $field["type"]) && $maxlength > 20 ? " size='" . ($maxlength > 99 ? 60 : 40) . "'" : "")
				. "$attrs>"
			;
		}
		echo adminer()->editHint($table, $field, $value);
		echo (count($functions) > 1 ? script("fire(qs('select', qsl('td').previousSibling), 'change');", "") : ""); // apply the initially selected function (e.g. hide the input for now())
	}
}

/** Process edit input field
* @param Field|RoutineField $field
* @return mixed false to leave the original value
*/
function process_input(array $field) {
	$idf = bracket_escape($field["field"]);
	$function = idx($_POST["function"], $idf);
	if ($function == "orig") {
		return (preg_match('~^CURRENT_TIMESTAMP~i', $field["on_update"]) ? idf_escape($field["field"]) : false);
	}
	if ($function == "NULL") {
		return "NULL";
	}
	if (is_blob($field) && ini_bool("file_uploads")) {
		$file = get_file("fields-$idf");
		if (!is_string($file)) {
			return false; //! report errors
		}
		return (JUSH == "sql" // hexadecimal would halve the size allowed by max_allowed_packet
			? "_binary" . q($file) //! mysqli_stmt_send_long_data() to send more big files at once
			: driver()->quoteBinary($file)
		);
	}
	$value = idx($_POST["fields"], $idf);
	if ($value === null) {
		if (!isset($_FILES["fields"]["name"][$idf])) {
			return false;
		}
		$value = ""; // <input type="file"> from a plugin's editInput()
	}
	if ($field["type"] == "enum" || driver()->enumLength($field)) {
		$value = idx($value, 0);
		if ($value == "orig" || !$value) {
			return false;
		}
		if ($value == "null") {
			return "NULL";
		}
		$value = substr($value, 4); // 4 - strlen("val-")
	}
	if ($field["auto_increment"] && $value == "") {
		return null;
	}
	if ($field["type"] == "set") {
		$value = implode(",", (array) $value);
	}
	if ($function == "json") {
		$value = json_decode($value); // not an associative array, {} would become []
		if (!is_array($value) && !is_object($value)) {
			return false; //! report errors
		}
		return $value;
	}
	return adminer()->processInput($field, $value, $function);
}

/** Get the box searching tables, schemas and databases by name, opened by Ctrl+K
* @return string HTML
*/
function jump_input(): string {
	$labels = array(
		'select' => lang(13),
		'insert' => lang(14),
		'search' => (support("table") ? lang(15) : ''),
		'schema' => lang(16),
		'database' => lang(17),
	);
	$return = "<span id='jump'><input type='search' form='jump-form' name='filter' value='" . h($_GET["filter"]) . "'"
		. " placeholder='" . lang(18) . "' aria-label='" . lang(18) . "' autocomplete='off' autocapitalize='off'"
		. " role='combobox' aria-expanded='false' aria-autocomplete='list' aria-controls='jump-list'"
		. on('input', 'jumpInput') . on('keydown', 'jumpKeydown')
	;
	foreach ($labels as $key => $val) {
		$return .= ($val != "" ? " data-$key='" . h($val) . "'" : "");
	}
	return "$return><input type='submit' form='jump-form' value='" . lang(18) . "' class='hidden'></span> ";
}

/** Print results of search in all tables
* @uses $_POST["tables"]
*/
function search_tables(string $query, string $op = ""): void {
	$_GET["where"] = array(array("op" => $op, "val" => $query)); // discard the conditions from the URL, they could contain the SQL operator
	$sep = "<ul>\n";
	foreach (table_status('', true) as $table => $table_status) {
		$name = adminer()->tableName($table_status);
		if (isset($table_status["Engine"]) && $name != "" && (!$_POST["tables"] || in_array($table, $_POST["tables"]))) {
			$result = connection()->query("SELECT" . limit("1 FROM " . table($table), " WHERE " . implode(" AND ", adminer()->selectSearchProcess(fields($table), array(), $table_status)), 1));
			if (!$result || $result->fetch_row()) {
				$print = "<a href='" . h(ME . "select=" . url_escape($table)
					. "&where[0][op]=" . url_escape($_GET["where"][0]["op"])
					. "&where[0][val]=" . url_escape($_GET["where"][0]["val"])) . "'>$name</a>";
				echo "$sep<li>" . ($result ? $print : "<p class='error'>$print: " . adminer()->error()) . "\n";
				$sep = "";
			}
		}
	}
	echo ($sep ? "<p class='message'>" . lang(19) : "</ul>") . "\n";
}

/** Get attributes to display help on mouse over
* @param string $text SQL command
* @param int $side 0 top, 1 left
* @return string HTML attributes including the leading space
*/
function on_help(string $text, int $side = 0): string {
	return on('mouseover', 'helpMouseover', $text, $side) . on('mouseout', 'helpMouseout');
}

/** Get attributes to display help with the hovered value on mouse over
* @param string $regexp regular expression transforming the value, empty to display the value itself
* @param string $replacement can use $& and $1
* @return string HTML attributes including the leading space
*/
function on_help_value(string $regexp = "", string $replacement = ""): string {
	return on('mouseover', 'helpValueMouseover', $regexp, $replacement) . on('mouseout', 'helpMouseout');
}

/** Print edit data form
* @param Field[] $fields
* @param mixed $row
* @param string $query query which got the row
* @param string $time output of format_time()
*/
function edit_form(string $table, array $fields, $row, ?bool $update, string $error = '', string $query = '', string $time = ''): void {
	$table_name = adminer()->tableName(table_status1($table, true));
	page_header(
		($update ? lang(20) : lang(21)),
		$error,
		array("select" => array($table, $table_name)),
		$table_name
	);
	adminer()->editRowPrint($table, $fields, $row, $update, $query, $time);
	if ($row === false) {
		echo "<p class='error'>" . lang(22) . "\n";
		return;
	}
	echo "<form method='post' enctype='multipart/form-data' id='form'>\n";
	$editable = false;
	// the WHERE condition in the URL is not updated after saving so changing these values would break Save and continue editing
	$where_columns = ($update && !isset($_GET["select"]) ? where_columns($fields) : array());
	$continue_edit = (count($where_columns) != count($fields)); // without a unique key the condition uses all columns so the button would be always disabled
	if (!$continue_edit) {
		$where_columns = array();
	}
	if (!$fields) {
		echo "<p class='error'>" . lang(23) . "\n";
	} else {
		echo "<table class='layout nowrap'" . on('keydown', 'editingKeydown') . ">\n";
		$autofocus = !$_POST;
		$i = 0;
		foreach ($fields as $name => $field) {
			$label = "label-field-" . ($i++);
			echo "<tr" . ($where_columns[$name] ? on('change', 'whereChange') : "") . "><th id='$label'>" . adminer()->fieldName($field);
			$default = idx($_GET["set"], bracket_escape($name));
			if ($default === null) {
				$default = $field["default"];
				if ($field["type"] == "bit" && preg_match("~^b'([01]*)'\$~", $default, $regs)) {
					$default = $regs[1];
				}
				if (JUSH == "sql" && preg_match('~binary~', $field["type"])) {
					$default = bin2hex($default); // same as UNHEX
				}
			}
			// $row is null in Insert and in the form from Select if it affects other than exactly one row, false then keeps the original value of each of them
			$value = ($row !== null
				? ($field["type"] == "set" && is_array($row[$name]) // enum keeps the array, its values are prefixed by "val-"
					? implode(",", $row[$name])
					: (is_bool($row[$name]) ? +$row[$name] : $row[$name])
				)
				: (!$update && $field["auto_increment"]
					? ""
					: (isset($_GET["select"]) ? false : $default)
				)
			);
			if (!$_POST["save"] && is_string($value)) {
				$value = adminer()->editVal($value, $field);
			}
			if (($update && !isset($field["privileges"]["update"])) || $field["generated"]) {
				echo "<td class='function'><td>" . ($row === null && $field["generated"] && is_string($value) // Insert displays the generating expression
					? "<code class='sql jush-" . JUSH . "'>" . h($value) . "</code>"
					: select_value($value, '', $field, null)
				);
			} else {
				$editable = true;
				$function = ($_POST["save"]
					? idx($_POST["function"], bracket_escape($name), "")
					: ($update && preg_match('~^CURRENT_TIMESTAMP~i', $field["on_update"])
						? "now"
						: ($value === false ? null : ($value !== null ? '' : 'NULL'))
					)
				);
				if (!$_POST && !$update && $value == $field["default"] && ($field["default_sql"] || preg_match('~^[\w.]+\(~', $value))) {
					$function = "SQL";
				}
				if (preg_match("~time~", $field["type"]) && preg_match('~^CURRENT_TIMESTAMP~i', $value)) {
					$value = "";
					$function = (in_array("now", adminer()->editFunctions($field)) ? "now" : "current_timestamp"); // Oracle and Firebird have no now()
				}
				if (preg_match("~date~", $field["type"]) && preg_match('~^CURRENT_DATE~i', $value)) {
					$value = "";
					$function = (in_array("now", adminer()->editFunctions($field)) ? "now" : "current_date");
				}
				if ($field["type"] == "uuid" && $value == "uuid()") {
					$value = "";
					$function = "uuid";
				}
				if ($autofocus !== false) {
					$autofocus = ($field["auto_increment"] || $function == "now" || $function == "uuid" ? null : true); // null - don't autofocus this input but check the next one
				}
				input($field, $value, $function, $autofocus, $update, $label);
				if ($autofocus) {
					$autofocus = false;
				}
			}
		}
		if (driver()->primary != "" && !fields($table)) {
			echo "<tr>"
				. "<th><input name='field_keys[]'" . on('input', 'fieldChange') . ">"
				. "<td class='function'>" . html_select("field_funs[]", adminer()->editFunctions(array("null" => isset($_GET["select"]))))
				. "<td><input name='field_vals[]'>"
			;
		}
		echo "</table>\n";
	}
	echo "<p>\n";
	if ($editable) {
		echo "<input type='submit' value='" . lang(24) . "'>\n";
		if (!isset($_GET["select"]) && $continue_edit) {
			// the printed values were not saved so they can differ from the WHERE condition in the URL and no change event fires for them
			$disabled = ($where_columns && ($error != "" || adminer()->error != "") ? " disabled" : "");
			echo "<input type='submit' name='insert' value='" . ($update
				? lang(25)
				: lang(26)
			) . "' title='Ctrl+Shift+Enter'$disabled" . ($update ? on('click', 'ajaxForm', lang(27)) : "") . ">\n";
		}
	}
	echo ($update ? "<input type='submit' name='delete' value='" . lang(28) . "'" . confirm() . ">\n" : "");
	if (isset($_GET["select"])) {
		hidden_fields(array("check" => (array) $_POST["check"], "clone" => $_POST["clone"], "all" => $_POST["all"]));
	}
	echo input_hidden("referer", (isset($_POST["referer"]) ? $_POST["referer"] : $_SERVER["HTTP_REFERER"]));
	echo input_hidden("save", 1);
	echo input_token();
	echo "</form>\n";
}

/** Create repeat pattern for preg */
function repeat_pattern(string $pattern, int $length): string {
	// fix for Compilation failed: number too big in {} quantifier
	return str_repeat("$pattern{0,65535}", $length / 65535) . "$pattern{0," . ($length % 65535) . "}"; // can create {0,0} which is OK
}

/** Shorten UTF-8 string
* @param list<string> $patterns regular expressions to highlight in the shortened string
* @return string escaped string with appended ...
*/
function shorten_utf8(string $string, int $length = 80, string $suffix = "", array $patterns = array()): string {
	if (!preg_match("(^(" . repeat_pattern("[\t\r\n -\x{10FFFF}]", $length) . ")($)?)u", $string, $match)) { // ~s causes trash in $match[2] under some PHP versions, (.|\n) is slow
		preg_match("(^(" . repeat_pattern("[\t\r\n -~]", $length) . ")($)?)", $string, $match);
	}
	$length = strlen(isset($match[2]) ? $match[1] : preg_replace('~\n[^\n]*\z~', "\n", $match[1])); // in a multi-line text, the ellipsis stands for the whole last line
	return highlight_matches($string, $patterns, $length) . $suffix . (isset($match[2]) ? "" : "<i>…</i>");
}

/** Escape HTML and wrap the parts matching any of the regular expressions in <mark>
* @param list<string> $patterns regular expressions without delimiters, e.g. (?i:abc)
* @param ?int $length print only this many bytes, the matches crossing the end are highlighted up to it
*/
function highlight_matches(string $string, array $patterns, ?int $length = null): string {
	if ($length === null) {
		$length = strlen($string);
	}
	$return = "";
	$pos = 0;
	// (?| - the groups of each regular expression are numbered from 1 for its back-references; @ - the regular expression typed by the user can be invalid
	if ($patterns && @preg_match_all("((?|" . implode("|", $patterns) . "))su", $string, $matches, PREG_OFFSET_CAPTURE)) { //! highlights only the first overlapping pattern
		foreach ($matches[0] as $match) {
			list($text, $start) = $match;
			if ($text != "" && $start < $length) { // an empty match, e.g. of a*, is skipped
				$end = min($start + strlen($text), $length);
				$return .= h(substr($string, $pos, $start - $pos)) . "<mark>" . h(substr($string, $start, $end - $start)) . "</mark>";
				$pos = $end;
			}
		}
	}
	return $return . h(substr($string, $pos, $length - $pos));
}

/** Get button with icon */
function icon(string $icon, string $name, string $html, string $title, string $attrs = ""): string {
	// tabindex - a drag handle can't be used by keyboard so it would be just a dead stop in every row
	return "<button " . ($name ? "type='submit' name='$name'" : "draggable='true' tabindex='-1'")
		. " title='" . h($title) . "' class='icon icon-$icon" . ($name ? "" : " jsonly") . "'$attrs><span>$html</span></button>"
	;
}

/** Get link copying the adjacent <code> to clipboard */
function copy_icon(): string {
	$copy = lang(29);
	return "<a href='' class='jsonly icon-copy' title='$copy'><span>$copy</span></a>"; // not icon() - a submit button would send the surrounding form
}


// used only in compiled file
if (isset($_GET["file"])) {
	?>
<?php
// the version in the URL contains a checksum of the files
if ($_SERVER["HTTP_IF_MODIFIED_SINCE"]) {
	header("HTTP/1.1 304 Not Modified");
	exit;
}
header("Expires: " . gmdate("D, d M Y H:i:s", time() + 365*24*60*60) . " GMT");
header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");
header("Cache-Control: immutable");

ini_set("zlib.output_compression", '1');

if ($_GET["file"] == "default.css") {
	header("Content-Type: text/css; charset=utf-8");
	echo decompress_string('&c0B/iDWB2P^44#dD=;_c;#GKG>62qSb]rF]Y<_(ml="36a&1SE)!LPxkxbb"%-&8J(B`P"i/1wewJa6Mk~7K-mjeXq6BKxg
jxR3V+WKhlCAT,Yy@R:+n)@*_S7votlh4y0:p%TWe>Zqh"bFuw,NT<21?}+(tA/7X1MrT62vnURmpqld/ECy6bRmx.lRy"Nif12vhMj-i@13KHtp6
f60=apLTus,C%yH$"`54uM4;iBUe&E5vc#VcWQTFua2tJ6eMQ1I-h<>hrWA)D~$WVm&*C5VbAXKYj>7FEt6LT1EK6PVG7s`Z&=)wOm(A--i@8B#=;pn(QxN(gkL=CU!-*3dxb;,NTS/tOnianZU-k~bnM-*Ns%!Q9%4]"yJ40ro<71=%Ce>X]iiV1}dXV_O
2gMWVwX:=6=
>o]8D0EV2y)):3E8g_o?*
E=734._3$=,ks"G6snZ>3tSe?yti[-OBJI23s+)u4hfv2UYr"z:DVyn;GIhz0"3
U]Iop?IWR+Et/Rt{A{4pwYS5Y5wLdIVk43>RHy.TfQakjZTh-=h<(*MJ.})D.:SE3(3Ew(m>]R3c-(LS5j,gZJ](P?ySgDA%g2r]pJ%WI#$uEL)v]&1CZ66%p^E2afKw!)NvCx9u)>/36k*,0,ck&V-yYCsm[a>Lf"s([:TqN30],h+D?lZ/2,`wFg<*j[T*UIsm@mhz=vr"3<Q
xzGffyx1HKTrf?yqAV;E(#uB]JkOKo?t5s$>T-s(`S,dixDmhMhXat1j4hs6K*o;.6(6i@Z4wDI?
WXCCstY_Cn<M-*J*3nf0)5iXA3?&Cp[f=[z)j3v``+~
U8uuhAL"HI<N7*a3MCHJhWY3cQ4:;TI0cFdHIXs3M+=,:K?$F;2JGC/4jk.I:@Ir~9vM9Pg`9S)XCO;2V4^Y$cDkz.urn[G>hX>CWf7gII9U28Uea<Dj&%HS-Wv^/>x:VSLx.Hdd~Dh*tF9F5&r&_KoE<d"MNH"IHC<:9mG9_OnlnYrKHC7V0jQ8`La:PP[k{"[!DYQZrNI]%&hMEQ]#canI2Sm.m::4t$7(]i{2b:^8fK24~1,"e0]kCZ2WpN74;J"`[V$?W^rRy@SF(RHI5
D_kL
W*#T(|S|VN`BN0P8`Y;./aGR
i81!v"sAmj^DGA*]EE`KGb7Tow0
&={Z=HG"3;;GPwe4,mJF+mvDw^+0.7Z7"9Ah(ZBZv)wtu!wxH-4
srY2
U5JY(x#K3M7IhG75J^5v>_+Wte^~HGh0>raRn^jArg0X+ji025pANWC^";fvuT8P]+!~aKCDC}Fk)%[8:(Sh-;3E;M<VOBGidLyu_=]Q,X%gI)$n:rJoN;fg"CnYt#RakzLlMsQQG)<r)h@nmOs[fq8.fRIw&^isxy.7HaHl)@nc:noyW2s:5VknVKU<Y~QJ>
aNM^8(N87u;%/Xh3XwVh+SRp76&],$ewW_c%^`tM2[m9Q}"r%{%S[uK56;U-HgX&qIQ]
y<<JA6?GkJT,4Z;k0y/@^5oh%0CALXND2n->gqH>KFuvMMkdHfE/JOd]jo,U3f@S_l*k!"<=u
2SsvKIUaucSQ45pX{w
BVF3eSJ#BGf|p48bFI=Mk&r~g*?ye@<^9caPp
v[ciivFIKUc8xnwVA6b7uWEkt
+geH,zMTKR%Pu/_0fd%j!^:-,aPtkn)085^wHax-,P6L!R?E2mO>$la(Gvn9DL9<B)j$(GZTF|8[-^ZqLBN,;n!*PKdhd(9~`<W@AcYW;cOq7KrpX=!/W,(D&8
B0jmw
0R>Bp-^@FoJ<tJ=%%F[i[Jb4BCim@p,ONmE:6EcS|.zZnX@
JFDl
/lmkHUPLGl]Y>wpC(T=Lj}:s[UF2K4%?oQ0mJ|P*
M>?$F!7>L`dWOdU%=eZ
#H
4CSUUiWewUW9.ZH*KhM#@a*SLdf$-Ecz#_y!c.KriXA2(v1V3h]8+!KLO9d;9TQi8ZCZh{L<gny;"<8B%:*z4sy[)Da!S*Uy?-E{a3_6P35"f;/N,&B66Q&&_Cxx]TeT_jhb=q-rF{u~/y6ZFq?Y4BC@fTuU/_r:
L0rszpB]`&]sJFJrhD/k]1Y?,3Bc,OO;}?7O.&py90"8sb&H&Yd)_$n^^j<uYl*`N3.,P&0SJfR8iew6q9r=obi!FD>=SuKLaO"A52WWECOe_4*f9^d"*)Xo0L2;OQ~^&c%fdElqv
Ih]@M[lZ/vp3[aiR[^B0UA,$Q[%.P>kd{SCdlb=2t:V5297[;ZpjH>Q@pL1W39WtHfyn}B1@
swZ:S(v$e!
$oVf%!pP}AR(aq"h;$Q_7SRSyZ$By)4HM)hurKzs"4WtTZrFhMmDY5Tb1;IZ:Rj&nw.8%eQ$Z?Wl<EVsT=cP_.h!Omf?LEWI^N~<WOGns2+P#NZG<T<;IrW=OtN.;.KO#Fa.p-X/Wc^f,@yl4*G3*?oP!P#gjP`*f.D=c/X%aA|4(17cH=@[i[ZbM`ldU?/ewv^JpReq|5Hk(Mk)q03*Xd5d+Z?>L3L)mWH*QuQ7XnLRyEGtMGsFi[$*m-$Z]6Z
.:fTs_)ZzreF!g6L]H-q_r<Zt6DfvPde!Q;&gQC?Hc0Q{@8<tV,P[EX?_kEgc^./|y7l6SRS;O7ZqKcdr@`1y`Fj;]{1i*q-I_%,O(V20>kR%Ngr`YvlQ<1m#GAi_8G3t
`.CUC&`7%l?-M:EUZfSTz0*bGSq6/BR^8N&O?M#+uxa/x(b@>>ZK?`}FsA,V>Z;A^_q%+]gu_7G+SYNI$*jNZ+BQ<,MYA[~oG]z`BU6mvGUX6v+k7a1Ysu.:F>^F~<nSr0,nL=b)})J[a+H!YqaL]irJ#2)){DG`W3dmz]R&Bd!Gfju`[>[KH</qDh3ensC7VQi^Cmb3$?ns8f#L6otz(AF[PH*Xqd3N}DG;nPkD&7Pw(MBnJn*l]2Q&5$Gyf`itEwb]>Bqb)I%yZffwOM
s/Vi_l?z5"NJx[J,uRjEhk;}Kd!DknLnByg>KyJyM"=5pGENt:9|c<K<MJMPu|xgk
6[4(?U7hwlqxpO8aU9S)`|]*I30I&a^)e?ytBc=RXg7}jwW.V5N%uvM"6UBjC#x@BY0{?
rpA%UB"*g7r0FN_,hYhf]rwMwrI073A*#/f4ly]Y9:k458M9xQEHh=?zy&A5j1(Ge6CHBfXrGZdtg7&-,;j,L@cr<y#=Eaqmc#.^#GH@sqXCTM^LorH*`k)w-IL|!mA`4!<ifF"NDab~,QW+F>^>nOo@=/VOJ3mPy$KNGLh,)Bnxy
L*$EDfXBY4fpX6!K
BK~d;?GL`WG0XAVQ|)^6sPxNb[m0&4g?*iE7sNs]r=(chx.h>#$t`"Vc{56<QUIlY_aHLKcu_Ed
F*C4lu_kD:<nUSUkd(Y5{Iv>OS1Gj61p<E<DOwJqHUXcWcYxa_;pzktr}.mY$mUy~/ey&Rr=`wTAbyF6u,n[_cImZI6AfAvy&bi*SgmQ`+$Z8Q"
VC&<,qOhQnk#odb(M_QPL*t<Wm,ri]ebTWwux@!]=Nn=E9i@jt~P{Cj(?G[v/F=r,=uxDg4C$U]oN?Nd@I3(>FEy?=aHA6PN.1z8GX~4l&O1O2*!g2_(KKVfp*]/VAz5>d~g
vty
Pxg!
3p)bM"@GF,jn2;E**1*_6q?0T29^vI9^!;bZOcATJUM-Q[GIij9aHxnjbD38EN0?:t[>C
gh39f4I$sw3@@,jWM`)N%-|2%AJ_8>b61?V%ll]M==vWLtde}UKyYt-$U&5G{,~q!36Vm]z8vY6*VtIGYx+"&U@=,l35wS0>4xTD"A>Njfsyg^xusc>*WffZJ>W[l$tRi"1LI<*#ZF(Hqj)EYVu.L%}0`
!Z}V?ikS*T0DSS:@oq~%T-t/l]BHN@M=?Yl.Ax:pZI_9FnAR*nv');
} elseif ($_GET["file"] == "dark.css") {
	header("Content-Type: text/css; charset=utf-8");
	echo decompress_string('"OsX*6/V>fj0U7wCmN6"e&&W%oaU8Rwigb%
ew<W<=;d^V!&RwR(370^#bNIuHJo>Gt*SeT;xq..*->-M.&0A2%9i?R-X$*A1(x6mU!XFNBhA)N+&vG[i>M"0#Z.0@~Eb?SXy#Lb
wXK{TL4D%dJhIMJu`]M/#4WAL/`z5b@]v>-"`J#:XY)9t}0d>F?uZ#bPd,OSt5
j=
s":IkFeC<D[wRKE9*&`(u@iQh-#$0I`weW#F;UuPQM6^j"P65T][3iU[*hPK!"e{`|>Z44FcT)awF]Db&cF)v7Z:bh+JmL)?pQO[C{v},7D8NT.kY8]P<O3.gvq^$[^FFq>t2U&1oU9fE&7TsYe5N}2X^%Old"d+vmj!Yf6;M@VjmNYDv[l`4%nN]fPXI}p;fVZB^
&
x:sm6)_q2K23,,4["=>[`+[J],d=eW;BtvOXw#R}-Sy%.+OK3MBv<!:1cK,"oVj??P@@:Qfr>f<tFa3Ki?I!jpypA+$&LsPx@VSQ-s.hT=+u(Ie@[uU]0t04(1O}^=0hBgHy+XA5[)p-uM;gKDdf`QgeY8r9He:fqJ_`FyrfWAfiSLw{Q9D+*
(`%zj.6(j7<_W`L:NT,/h_Gi#,NqEhA!%RNa+Kod-bxre/oB3M].rorQ]ya3l6Ow::3wTAk@Pq3JZ`/E:S;9flS<eEW9X(G;9YwpAerU7x[.QKj&bIa3XfvMWRKtE(a,7_VKn]JLC]n<<w
IUAt#WNcR-qJV(odOjaW)EN$B7s85S9ae0(J^OzFFdZ<6<@>dluO0!Rd#R[YH:I6|ksVK-]BZ6WkC!SFIAa"G&Z69<Y.[&R_@914Rl?`8uiD_w*nT?I.ohZ`[');
} elseif ($_GET["file"] == "functions.js") {
	header("Content-Type: text/javascript; charset=utf-8");
	echo decompress_string('(kTc2h"G:(5wgnV>>1UtYVhg*9Bs@(PYm1e6Sgf]hZmDW?"E4C%.Y:?"LY)/tgpUr:GXaWp2Wsv)zBkFMgMn[HT%OWLL&s=Xg)XEKotXKXif}Hn]P#s
_UtTYhsK*y5FEdKvjVZEUbV(`XQ`dQSfPqu4GPc]X4Es$Nur~Vhl`OFfCu)<%n{MBN$xj
NMrO:4K_F)a1b9gm8@R?E21p!fKHOfSLk@nIP*2Z{kp&NSZtdvn?oIMlG"ZxSsn#bgLL$b7?dZE-Fuia/w|voI_XcW0B[jq6Sl0ausJj(A`cR1on]wj>ijTRk_cPVNup;41u%<#*{ScJnm_q7M8lna>/gn<WzE@t"rkmQ;L`iK|WZi?l6b{>BVC;A0;
<Z#5sHgl8z!&=aBIB
kW:<pMwW6<cm8#tE9Fd0;NsT+9WA-SyIlUE,`WDYY%Rl|"DvGweQ|PH-:oM#gP*XsbJ4_$&cS$|L$YH!Vi9%CW;thJ3"a[}?,-T@]VKVr;*8%B?ThgCgUFq35T`h!og,PP,I1K7*O$^k)DhZa];6b*"a89rg$Dv7-4!_X.gD_@n0%61V$CXI&wj6!C9oBokiZ_V$$fUOw5t^^&)WkU7i
][*
yD91G.f}cQ4!rTrzlXm6fGDh$Lht1~3)^=cF"=[FsN:bo?#G,723V+.%<XKHWg^Igr,lH<KHS%l,va6SX7o|#qVct[16)V0.
)Fbl%dRC.ljTmUA$`68xT56lSqFbbaBF6&}Id"CRa=,JHC{82Ki]#26C8W#9yS|EL,ZS:e.%<dOP)N;8:RO?x4^#WNV82MiJK6zK8(>aSfuQv7,(l*CsBcnL:_O%P./">FmE<,LaDhud`&K$Tt]6|u$&Hw4[~gSi.J(g_3eUtnO%gU>Kcn["kq5+RY#<N(IjZ.70A/?&C,@nLB=%T%=4`#-luq(*^u@h~yfcjb`2S"@z#thfx_>WDN1#-H_kXXD1.8DdH</r.6_*uhQ,|cSuWvcUN7/RuBXIxR5o$]]F7=NKU@3A>%_C[-HK52rs2wOx.dvLS41YR9#hW;%_cctk31EDLmg(CPviU4x;1gbJa86gjfQ):jhND$UqhyPU]^IS82FLBcXHYx^s![KKFHe5w#n*ZN6Ke^6q#oYlw#3=6xZq-MNf$9y87D#%Fr#91Z?ML0ltue&)eCTfDI>X>F?OsG3G1er%f$K!wtOz%0a$&1BAo%b"D=k:u1uBP]*N&H!?argpS>B7&EfS8/!N.k)
=qP36HjwI_In$$F8#$tE{DgGIK{Dk-fSc&.Ih<cU^3Jt]9kbIgEbAl7i=kChzq{H],!ul_/P[ybpZ,kP#iQx@"ow.us!`)_.-@jYwjv^~e,M5+abBnbO7V%9VwCfm&<`SZ1WCaLMyf?ZEs)v[7pBSK!w:vYxA`yBasptM2DGoL?s>v[xCcd=bw]fE,t-g,6!A+(aP$W;H[3#R]y+]5Kthi_g5E:ob1{"INt7._Ko)G-4Y!*wPT3-X.LnSWggEbI*/u+SL)wu9&$tjXsK_a!A
K>N)g}&81;WD6R7WF>nunM^u=I:$wFZGeFX`P59&Rt<K,0P2Up9DS_H)Xvy9ZWdWN;@{X8f2M/cZC}*4!,94&s!Ks~ZDvDPo!9/:T"]f8>@u7j]QWa>~><kgdf@L"Wk5]od^eox.K8TS,L7!p_[MT6IMd1xW0e"nW-ZmL=[tgg"-UQ#J"|6=$,-G]sDXZC+{xDYoFl85opwAx]0hi[6%YC;^:v&S/Q&}bR67T*#Gf.#bR4XcV+dVw]Z*B:*LA^MFnS1.R4CD@l`w,n%c6yah,8DkMuO%^"1ZP-/?_(]UZ?djdw,/`MytEzNB+D_b
!U}
YA)uYu%?SeBmpcx
U?$z&#R#@v#LOH-v;=utyHL>qeA7}E)taJ*pDLp_Ri]</gw&kN@N(]uS41oEXlO#")a:^bzh{"gkdT6.9"q+b-=h<(}X$0xwDNKKc6rGV_i(~7L?(Z9C:-](3P]$!MdvJs0d._Ihb*-+:sNhj*FK|V6$^)FeIrtjzVE@S%.g$"yKb5xrY,c3nWcwV
HgVB1YbF<L:I9onx|=bIt];LDBn6^%;(xC>=6_;*{QLY*pkfoh(Yad2tu,S"<!x3)_)7ACfWTGJ#=F<#%[
=EDb>m=4buO]p-Q"pNN<XUVW!Eg2fK+NE%g=`zY|SowRJeafjd
tObmB#CGv0MZ1FW?43GgZlC(lmIlmoD"z^sEUGGkGfvI~GB1xM5^9li8usj%RPtXM=Htrkl3][-85,p6|XhFZd-On%l(2/(,lUg(p&<B):w3em!+)8Gx.i)81QK%_82C`Scu_L^LpQI5#uy$Z=?4v@&^m.>U`iXn[wM
jeHBlCP5)XGP2B1T_yKjB@}%&;-C]Bsx.ctLLN>w/%7="gIbsd5]b^TMJdpW2lk]e/"`zKb=N<Cq,d*^a`|9IIeC]fhMxh9&ko2oGcDR_+W4j<J#J+#l36M9_[.m
+aN.xG5_<B%6
dOE"a4._q`fpVB"n<*stR.bK-)uek]}iO*reW?Oi?cxI|sv+jbS__b$baJP*JI_C%Li&go<-jPxSrd2K=5L%7iE)#Y4NS8PN.=sgSoG,tEN>(SC#QdB^%K3pbwFSTLPT]5^ouR,I:JYNO2qslS_MBiNQ.wh;Xp[f^#o<U"kS&6AejJKKJU>uL1=?byqr`1]T9)T3c9e9DeJo%wx>o?>vgC,+0lI#`:EWlA~:o=yPe,+l*;m=v+heUZh6{!z$Ra~etQ
V1&1s9Syu[C14R2_Os;FRt+@##SQ
a"&c94
Jrqo^NYI*w#Pm"p?(493DoKQ4A^w.(+%NPW_,B*lB,2^DE]C/Y/E8lN~RTIF$$r">idt9,HV"Cx6E2
@t^c&A)kS@]h=yH]|C4V[jnE4B>L]Xl7DNuo508.v`d#irI^F#fb5P;g?Csv%Ah@Cpj"KbXBX!(PAqMS9e5xS=9Wh]!4wGYg0t0QMS,nsSbb{.hrv_r#;B2xsh_*!nJ&N;M7F!}M!)wO{o
WiW5uK=eN3*,sX!rCd5hZ"T~/Siov&f+q6(gBslU#qe-T[YewGFA63o8wI;3f4.YbkGzKRjI(#-GN9y(3qWTc6Lv>5!2o_x+;kJ)(UwT8EMe^yrEd2tXL&EL*3dACn4WQFm6ee-jSAEkus>>9[T!LBEh("4[)Th!FHTE=0]FL!:>XxB;gqX-WN86-~
{)8XzYHpiZO([wXVg<pmU!,!FVenl^zpj:HO0axA|!#@%Q`sx9VLDRa"Bf2.^W[O!adD.+e(s5Lkn-FQWcIlcc|VS_pgYe8Ab>G%8@/E`NVq.3@PT3+IXt`a!IO@t[w8/&]>F">E`8.)}X<CTF^dlY@ov4:HV-IPO.{?N+F:FYAknT:/NhNvV;FtY:T$@O{.*L&jOS
!cL4Hf2@!@d
UM3yKP[E[cRxov;@!umVB!/u
t/cvqI_P")r_`JCUx;q$B-fC~I`u_`I_9y?UA6I9TOs<8_f_Yq:qG;
IxACSTI9MeL-`29]x*51"%XXRNF*Hnmfa91*!F#RusHXSutmeDw%S".@(9L!$1LbE>Za<;P{D(b~[])
"4`TX}QGR~RFrf@aNo$1F=3.1G7R67U[]a.T&nwA3o*T`!P]KN#!*KOS`T5k"CYb)+d"cQ":,oqJ3+lG>6p&lD6]K_tvPE%U#ir/tm]I@lJ-K,QMR%,@
U6L$pxQ[f>#qoP%MaV};QM$S^h;38buj+)lM"6BpZ8A^nr$-H(o8OZ9t$Ap7Z?uP#3.aOslOr+a]wP[Jii|jXWkYn99Dzk$m!_:(/hJg
_7ZJuhf%`y.<qGHuE&OTSNP"C6p
@eW>f0q&R@6/)wLcsFgjk3Cb[,67JihQ,ifF8o]#+aeHMWl|m#DxK>X8J1b[T:Zzgv9..eq)h9Xe@p&f);%!O2QQ:Bk)683t1ewNHO9+w6XHFA(ZK%]WGh.eXWIHgn)-c0>mn8k|8Fdwn@tkx3G>+9(=
@&4VmJ7`tyu;h3,tMcB+qtmR"c.k{qIZ@C];{*(bk`gV
/c8{#e"%0k!Vica
6_9ZG(sQmn5=i[rimam$k_nA2^fo,DR[;(KLF%W}Yd-p0J`-3lV`1hr1;o2=r.ldLbrs#VoD@vP7K,,&P@)oh3/YsYuc"li?[}&V">]I]fE.K0mU=1Z3BYDanT8-Vz:bpT8pI9Ln^Wj;v5-277L8biG`RA2JAGk;b0>oP{,Qe-I[DWe]ou1Je.^e;`5D22#)5U9c$;=%(f#XOz1A%x5
@Ltf6F!qj8+{/k&^Q<YFbEuoUF8*V;d9P<]7hl7~0RIB:UG5ZyG_]Yehk^HgI?@)`!P0BCEhPqEUUf-GmEl|9^pN97BlplcPhd3Y?q"&v65fIh$,_Y>9PrYA??KobA7fLse|]R5hN@b]+6"-Ch78.V.FEnadNfXd^XHp?00!`cB^j+p*5tYk4@@DD/HiCKA6h[6Uu3"[&_n@JU;Fw?r#fqgsM
$fCZup4Z(*x*,j<..P%Vn8deM8[s?}B4OQNh<Z<Vb`>4UAReRW.S8"rI+z3jy4q|e0:M;R/NBJ0<o@4`/z==]=O+P`<B$m<ChPn^Ga?Tgqy;%-Vwl^@/p6^F)8"m>BOS#f9bD#?uYW5QcJ(bgP)8D
xWG/IX88IE3IaEh=`&j%R:eUdsb9#dcr^L05B^+Nlk(xQd#*1XA9Wsr(,*&ZrKdZVnhLA&$RKKR)AdgmG7[~xRC}.#/E<ssmq%HA*cA4n(MSfPa9FTKJhlRib>oAD[hN,pLBNz>`OMtKd;JCLg0kJ#4E4w<YnCl$n0Lo8Q-DxXmf>tqHGud|kDLxM
.h6Ary;6!#IF_avwBnF*9}LBK"v<L;]SR`iaX13<A4h^T:.h$}6y#?W`@>d29!1o]3yrSAK6Y&2DH1VT(W9IwgY@r%71G/89<ERW0b^!5c5oD,-t`%ur@(@KYvCA"N2JTia
u2+c#Lof//7Q"H(|cs,^${+$Lhhh`m0d#R9(+%H"u~gl/UKYu1R)6jwBk^#97W.nFLCX?&Vt/
?c0`4ZRQKD@c=1O;gUJ7
~,C$TWA/pP]w=6BSL?Z?"(6P)m0^Vv{Xt("rB`Z>WBxY$C.@^dxUKUHw&9y0b!c
PhWG*@DBon&mCH)jH%{MU6:eB[*H"8meCO!nE5~nTb`hurXCzI$`a<WK;oLdssMY[BABB>C/R4k-x,clHb@E#o`"J8#osXjv="+xrd+PJ2v&P3_[K@ubrJ~I^Ziiz.iekoh*4K6,}^<MvG|mq]c?0RJZBdI]"Kj6^J
iI7
@Ag_7U_^@gP!`
xd6o#=&<h*FQ!UyhkS67]yC/cf7F)^0EJlX[lWz"Pq-N&:[9*YL/0ST]VIV?L2TLw"s_i#Z)I[TNq>.,B-#ACVm_kOlDR.8{"<T]Yq0[AY=[Z56JP+gB;_,nt91Q,D;H8I,Oe+=;**(3F}Olf(,/!Yy7#lLqqy6jwGlhg;CAoB;SS$g]#:NWYftN1[#]K~hb_rliM^]z_1I!:8?w^m=v/2N1Sg:E2`b%pCFFC2[:f/Q,oD]&
]Vf5.jQtaBA-?*4=*@5FOg32=2BHbTNI)CGdY]CrvT:(j)J8%1C4X5C/,#1KlkYa]A`s*.%ZL2;H#xXiM5VIELHZkpL%ouz<&kr/}3Y*
3aCvslhD:}@>!o>;+[214@w>Lq]e,Pg7-0eopR[4U_cgyL`~ce%8.2V[*AR>CAO[`kRqLwz!lOioGr#VI9;OyoD-PF[.7cZ;&lN$v;UZYxOzf,jYF%:k6QLhn<F30})-EKO+N|xDL]ew2mi-SD/ccsn{hXw{)#7eAXTw;x!L_fP{o>J:96Wo4G7YC(-Od>Q/o85e3LOEQDI8[D@xN
m;nnansNYp/uwIv;[#o-.gdob?J1>A,@MT$@t!wH<`Y|Qw<8-v!=P"WT@Zt|<@))v0Mk>re!$j0o?%vvd`chQgSayrIJ!Ux32h&LXG]Aj]l;sS5~)2w~h#pxX4@jolLDL;/M*,^3,QcbQ[^p4YiilcGg@-+CarY_n/iJ1p+;A`CjHsjMN!2+t|TL0t>DHVOT-LUM0J5GcMOuu4^|QuTJ4@QoawNFLqkJBz&)
8lJb6O]iL2_[~q1"Gk04~@.,g@
;|0]e(P;N;-r5(9m&,8[j$hPnQ(1/{$ga*VfE|$f,"
6?XAvhC@*:jRSV4V0c20."HH!qr#&S/I*%NPJ5yyB^%+"^tVlH;xi64iN[;pSUrkecpq@
UL+2sr
*64z"*3qI8,Ij^fE1Ja
H8=r4#>>.mFkn|9UMs4LVTt-"2*DXz!O#z@kTZLtS&PMyxAY81.45Yw1MohIuu^aa*5
?]E}Hnab=?wonHM|bLQKT3=G7!fT22y+Z~9wX=->K=Q%]T@UgMnVB267!<YM!wY
2:2zA[f.C:kTa9
rbpCELwnn-5@7]<>u(@Vqs[I$OPuB1xV;9Y(gk!7x_|<5GK3@,*p#KS:-SyaaI)odlO/G&QrB)8:VlOG&NOtlvYAj,HZ
F/(lQ^U-w57"OibR.c[6*A;FWxt%usK$53-"oy6mAUniVg.6A}+LotsH<D3NUIPl^7?4Wyh]hg.$c<2)[|gBXvwr6`7VyKjSUG$yi"=8&&"I3]3-Sd,4HA""+/R5.JW&i/Zx%*N(m$<><|73=(o:D%:e?Rqqt;GmuA/!aw
ip`Q~Yn7D8dGvI}K02vljT(k0;=JdUF,p8vlM=(+gCoGM>I%^agv(lW>Te[^,9a#[]HB-d(tpVK#{X?*xNecv<9BGqz/6+ORk_/
DNX.o6tw_Z)0N(5[k/Y-{/f_(4Wbp3!hP!q$hm2E]pbh5nVi3qlZgoF1#S^JA"vsuLz>DW(YH@)!ny9rm$+TDDPJrq87^#b%:it)z7+U/l@i$;~wfvE^J//8rBKLo$Abi+QV0v03[EJz&K<z(Y&qns=jm4<pLmF>Ll;!HP_>;v)X~Avlx/#4D(+OnaQj-y*IqL_yeyqZ)S{!/Itz)STwW#a)wM1.CBd-6wjy45)FZU=XFLs/74S!mI},>o|oAV?a3i7a?:a,;c=wNqS;|(RiGK*6Qjd)>@_Z?7$o":kw3Q*6P9qKE%/XEM+<XX$u9U@tN!XQh]
%F[A+hxK@rT6.<bNmzDDfSL1E{/)JoDR/4cO*#H43kcfihQh6846oBm5K2hfFUKB3o<}=T&Xg8;5
jc}gF4OXny^ZgN>UTs3U%KH]%Xc[;Sgjwyh_v0#ZEmqJr0wlCv)G~+lS1kK0fQ!&UR[
M"ah]rMXx=iUvX~PP6Z+:259R$
:k_b-3[,g)bnh8epCB_03*UZLP2R<7=wf}@JyjN0fP:)h?XN$8F|*%E?43TN-8yM3~$JY}1a
iVqGa[s0UsV]8<:eb(P[tpyLe3V0}eH5F8yA<<gJ!Tpl=p74EOy$n&7spEhDDU#Z0@3^aO@Z<tir=5lu7x9QcR*[ZE$m=3/R,]SRl.lSF9td@Q@!ORG[o(L9Im6woQ4.@K$]-&|w2na*LeK2svZ7mCupV[?sk]-8!8J^!%!Hcr
VJr9;Zc?66h]E9S]BY9&g6e>oyq!#mlAZnng]xdvo[`n`X7I#2M?Rs*_G^5AAr+S35qACZRJ$vlZ.6+SBCEnQ9/FPc>v$:QsQ)P`,mM1!SKjOMtn(-JiA31MWq$R/e5p[W0GLyS9pqQyfx4F,CiRL7lHduRWNnrNn1[#p]<uKh=Dgoc;Bh$qb-Z:^fAO2rc|akB.Ak0lX:EuBzq(`=)r*Fc"Jv@O43:I9RUo:cP#[@A}3$HO-K=4jAmlsTJ-2".eS9i~eooo9T^+[5:I(|S0cV<p
sAF$BS^SjW..c
2^cRR<gCkuYT[0r&rv64}Mb5-(]/wAOiyQ6];Abe!)p
}BEe?$%/:%`fSrn20KQd9#)6@73!imCd.ya3(/NdO(mr|!2>.qR)8mOY]KX-v0~r9ZPl.CWhDWGb+$!gs`=%mG/;2N]t|ST=
ao20c1,BAkaVF,CLMaN[q-<7M
wqWy/qm8n@hXrjl^
XMG;zf9Gky8Ao)7vTvs9(2Qw$yN.Pob^g@3.QDQfWnKD7G8:P@{d/*B-KV
J#$3dyMgBvq8FH>*E:S%Qphz(s[Pj&ObW&[gqBVA?V6zm;,|Ge8?[U8AiK`%R!
ca-Jrl*(aP%B(^aicL
]3p|eH0zOtoV4qYDS.QgBO<6B=`MA_Dp%Yo8@b!4o4t4+1G^3O+!+n<At]FJ!Y2:uGpChrSHv(m8I*.6G&Dd-Hc,Z7rSdYNDx7QBQB+R$V.h>O8=e1eF90vDWDu5oU6vt$;w_16lABQs.OQ+o.H]"!3uwp04aLL#U43lDc]#Rt!0jo&`GA1Jj$dGLl@K-PkfCS+UI{M5&6*JuCdkA|_Q${Q"uc.{arXqY0R">g5r(Y8Tj=
<^tVq_,,zuL.2JX;PBPocJoX%l#Zil@(8.5)`iDH~a2i>!{,O1BWBeTN:y
^g(<>,k<F5weGk>vDVM[+IMG#3#AeYucf}:1kD`+;:G&#(7akoTC%AeR7ADzL#S!Q[*N90TV]]6hFx!#Y4m3QkE*.s[q)|(zH}1;m$Wk`b.8m_=(c(G"ETeSbhfUgsmqBs^YJmd3Hj_1Gq$-r,,shs)Y0/HH:y<gOT^B+t8W3J3mY"dNG1RIDy@]6(Xcj:(J(6,W;JCzW:b|-YB&KQqff0]m3Ehz0"j0?aD1-%L7):6J=|g#U]d@"#
?Xjfw1k
&@=]:BT5EO=I5;ZUm,x4qVbT7/5-B14>cUX6t(dM"-wOQv14QNgk-KoPtEd/
>00,,K^Ou#m|r#I,<SgVA!/6WeK^Y59-mW
@sY7xobZs9DxpLqa$RCd(f~!^r%Rbe{@D3*f1qQ`j3&&<E5OxqM"xYiXf"e
]*yJVL_q#<>OeI~X;3}!:mpC}Gs8y/7+m)u!s8:CM("
03M=APX*Z/,:l&Hg]4DWm4`cT;H=
:>o{*n,(;E9]h#;{Ozx=)*dSJQ?L1"2H_l0<mI0Mv(Ir++m,AohfDc-|#LQ4.cQ&,Om|2I+UO|WxO`g!tD,LW|g:la[Ac<ytY
M).wCMhykx(NY@V_<@i}.0B%I^DP35;uxI>v`<D!%_%@YI${NOp<@3d(yc1%"qth7I]^B{`d7evqnbu[bc[KsV*10(v@<a<hy|NHqz#OXvmCH6nE(&h3yVX@i#OX?;i)l9Oqe&Bn7>DN6z1Nx[8twK&jZu/HL>+a18E,GE&IDnwPWy7@58(Vn&vZ",Xu,*[k.a
;ntl:tYX_c#CM+:bml_+f]
;E;ps]0Z8qx>YEFl[|z!B
"X]S[Ec_scul>rxsypy<;lB.Rq0L]-1("3_*x|-qt:GoCR:3!BH.tU17>5$>kvYQJ+skWOi9%-XBAi6&nTC0kZ
|v>2O!$#l;#jI<e-tAm7r/1=.*b2Tm3$gX=$:W7(]@r2)dF$I,i5;PZ,FEce~o+[Yg!`{t{md^O2R]qDr/IO3H=P#s?[RqSX33deGGWdYKr
&(p(Y@xuDJc1/w~7]5(f?f>qrb]Wv`h-L@;wUb}!Ol?a$vYD9#yJQSY`?Q<(2Rww6Z/v!&ruG7Jv<D0xv6O^8B>H<Zq]x3N.Mx8QLT8o[XP@a)K,giePAjkL~QN!dH.*ZD-q].:e)7c$gHomOrAMM6g4j!yYq`Ct^Q:Fi8"^<`g;`n&v;FyKVAlecdbaC+R(=SVPp>5dy]D05c"O(nu1gs(`fhLB_A-G>eX#FB
M+elGy=uT2!-IW3@xc:i[Lw"L@ENO~`noAKaWyaKJomIV6"zrL[KT)ru1$AhJ`V3bSK2=U-^2ErbWGJ*0bo*1s>UP6uIP_j9L$"!OLLfeiG[l%
44TolKY[s5089b#7m>9/slj.):880<2y;6^i$8c@wMzr7,2gZoiD"vJD(Fh+quW623[;0bL".f`J5:7<4!!C+,9ZS+xZK%ux*,N
(G
%rw=1tCgv4GH&tJNF|i;eQOJW{<ZK3==^4QiEcY27F
S=uB.DCeZHzumgJ0HF]L&tWB}qdt5N"m!%O[5gy,NZ,KnCRsV&$#1,O#aZO(FE5tC+<VPmraN2_y6g4V4epS/P#8C.1;UJjL]`URko2gckR%T/Hx7&AfS4[E8nn(4@A
v]eb"IPx~ij=;4[b8ym2D[UI>Zbv9XAx|E*!dxc?}Oc>.+kqhgz$+IJcL.(4r>QjhDX$?5a"XBJFZ-;$hdR;2gRy0;C.Y!h31!R3>cEhDl3Lql2Rd$&i|eh/9jknnRpySDqX+g;f3V,HA+j-N8q@@]SbZ]wQ7Gikel_TIH+SL<]nijAM
>zsvL;hvO)W(KyJ?eIY*_JB1Teb~W)7A@eR8
tnaQ<oIfsc-,g_+%UWd+U
+4;QWTMkN8(Ae]ff|P}5H<B5y#5M!5Vc#Zyk]?yu_L7VyOcauL+Khs2W.uHmuSXre<*q}gDh6K4O6NocptPgD*7algKNciEGcZ|_H-=(es`UI^7M/BnEQ*h$%*K,iw^
p58HwCn-OXh6kx,XgraIb4cp50N46waj=7$ZObqS]gp;BfN[Qocj.Ca$KelBWr;lux>i+v4(9FIA1_-y"tE]9a1oLEm>rTfA2xR1/tG]@4e,vsVtHi{<auF4L!CQ[[R,k(?hUn,J850EXmx,5-fZx,C`#cNESbFA
h[cbDO8FL7=m&KE&!Ds3I/f7+?l?H7LV2teYXlSD%Z5UEk
%=a8
x{wTy:mlJu&=X~4BG,_Bl_yEaXA+3T3OyhNuj;Gxg=v?n^PM5s>c7=H,RnvP_.DoK+8^;Toe`cn)m0Rl;
wELzFF;>yN?+1?l(&>r"$kd9bqO^=kSoTF*zMI*(%Q<(]-5nR{`6Nq,,+63u/?"X0D"R?3kb[GE)seVG;<dc_Uln[E3^xX_F)C_jPe80i54L-50gfk(N]ORP=6$Qr36q`p$8vM"NGOOYgH9i;s9Ce#eR[aqMaCsjKyM}t>-CF.ZNp6H(!]5y#g9p9C=K7N9[<.yg6U*Rdl9%oOG_mEq|iPx"9?2"m#]f[Qn@^rNMK8a4t9Bl1P5Z3-PwxL16,q-:AdUF]p>xk:]!-r./@[+H9H%CxMg}IC_J1tBm+?yVA/,LX+d?W~UcPKy"^L$:d>E<E~I</C0QsuA>gxXWxx5}9BQ2Rpd&E3Q.Q:WeVa<ao_@m-8Pfcbh0;*JTnL7#t?uR0(y(/^erRr9l[Voo1>sGq+3MWo^9[^&ITDChklh#MO)Uw<5aJi0[l
[q<BT2U$F*q|W;=%,?O{/O*ZYkHDN`U^X[XDQg7Ya{^_ks"o?"g8>@jVrMa^Pd#djdHLCzsaq[dF$}fLgis@MjU?$BEk=&p"G@kZUZe~g?a{
yEV+mV5K5aTF*$@gSE]HmW/m.3K]|
KYQxy;}yi?sNK"_v9mEa0b9`jCVlrYLj.n7>{jS5qMEDyF$W-rU]s_xFjNnxVa]Y]m=KvP)LMGu2/vk/Vm0#&h#4Y6
i+4XG6
<r~u2K=:FyFO(b]1>U_Zxm;R./Igj602T?=1wu=oe4}l8j<aS$%Q{2XLDg0sOTISBn{B+f
5ju2v"7qZm//>8!VV%q4EBhM
31W.#..n1gm2&M:Vtd4&pkv),OgI41zW]p$qG>*J-g>5>6-yY5qCfdpbe<DG{LJ4n""s8u~<{3<i@6P;qBv%GbbF^k-i^$LiB<8#Q1ct~]%X=W#rU$-vLptN+5Q^]d4[XT;ae9Shf(_CE$u8Wb]3T5x-5]&1Kw*D2"/xuM^m^C`xP0z44iW.{35kSjGRfm<g?TJ^dz!K|D[,5WU_kMBv*USkiv>l5)NiZ,gDGHvX=PA
]Z+f^$Tn9?yJgM3x:93#o_Ph8mq)i#S^#DVm;0iyLDrTAJBh%6&?+y;esOb[xf"*T,=YttyIBBcq`&J(ULQ6qk7j5X+r;<{b&^;G{(EWWf&k47<;cQ7JXiG*_F}$"L>;J;_1s(=qOpmE:$1>M+&*pxtfA6@f@v=1W^D<u,$au7HEv?.B3E;fhWO)1/-^DEt]pT63YG*NOd
etT$[2Md:
a0#/ndOB[L[}(aY4:_*vd6u%==sf%W5"y#SaSibMLak<ONrr3v,O2O%z8S`H,iM:TK#!VI6#+,5Vf640s#bo8R*-1J`XQ2QSo`3anZ
P`bRbea;*rj
@0b.y.X)VMP5+Hq]Q7{*)ThIn1uFR@iHj-+w(G@yCZ|AREZMkm9<&m?s#@V1$9O%ZE3p-Q0`d_KXyQ{FXz&
4
X(jP4BHG}+SiOUNZNmlu_8>Q"GB+dydBT_~<?XyW}
^XqFF+C#X&vAQnC=L4erO!2L+0
:J(#b-uHAxRnjmH3@{RY8X.V&*(
]>6,YTivKsYV-%QSB[<xf%@L:lY.IO(x0x:/e4^9Jh;G9b6qF.o$iz30M(NNA20yC;T0rfN9/5L@*c$!D:[o_,Gk55-U1Xd7pMw7MVKtq>"pdgFHY)Gf-2`;qnSCkq"Fr:!#K9
B.c>EqG.mw)=-XRumndyT^;(YXBSTuDli<,IKNDdo@7tr7"92@]+$9z5|BBU)&U#dKd%<D|+8t
vjYm1uJlrG_n9WX4l8Do075=9vQRQ07yK]B1vx$Ag~,I^@%`Z~K/?9+~b$G|HHj)K;qHVH`Ax-^&
y!uy_Y&N:)s6cqryW=(O^AU!&_W/O=3G_&O`t+@=C=9?{(oJ{n(Rlt:,Zw^-g>5?M/:(25V4Yj]6BrMHW)J73,ALV>M41)-L.gN/HEfIK.iu4YAk%NB,_A"ks!%CF=]4j!*f8eKUsvgbi$?Bq:<#>PZ*8Z
D}2_4HQi"LZbnP2_?QJuNr?2>tZ?<}*L(C*(,$9ZIj""<v$@3ictYF(Eea8]I3U-YgCmkhp/%qv@.F@nmZwC38
>xjv7Q-BJS!J+nlvstRF!IKa"=WfR^shn];94MPg<jFbU6
_;qY=K/`f_oWL]Qe5SI]g<te/ITp;IU&Mt:#Y($UcvDj>d:YooV%BRODLC)P.RsOf54LjW]L+a
bgI0?vw-+G=HO3;F2p[!hicdx,i;(.FqYr]U&"DqM"i3Zt@*pA}.egos[*AM@O$rK#}$Qu#Z|,RC5E

]I.k
V*4*M+V"h#Pe?8`WBKWwZEcGF%Bs7)$`*)CQ,]M:&(V1gUH@QEBN1f[kTRPD7}_b]~N|qE)~=2Sn(%y[mufV*[!g`d*7LB6|E%0/(KPSq]S@MHqExo.J;hYk:1y7l;ZTZi8w(,^4^UB!*HT!gwKs=m?yz%7x_g<E5@6|?<+6]"0MPJl^YmSUuBTpLd;04-GcKq+.?;ByCYD<R!aN*
)
U4v*Dd&u6slNwnb$PMP$bkkr
`D^E}#<T]DjDWvaDgX/PJ:m?p
}^6&;BB6Oab=twDD*02VYH}1wv0H6>R,8fTk/iWdHU{X|?HN5HhxA;Q&#S%#jye9F;xCdyDb)`vm1%xmS/_.CW2)uTB!$BA1IEa
0&e#=^p@!ZHDN[L#!5*a<P#H;n}vOHSm|*v7WYM)(bMV`=pRFq[B;+hb*/58;Zg[py!Rh*qWpAA6gF*I+0@gFpzh]Xdx*(Q7kRT8r=C"87:.n&pUVI5hZV"d|5A/L?R=_aha1`,7OPxK;I5:|pFmA%C33HTs5YmaDnYGcn[jJM<"2OXkGyP%D)ou85VH?Sep_^Dg|HK%g^0lmE4]1Y7!@;v%TZ}l)am
qO?]YIGn:90qZ0ti:1WT"e9@
tD,DkVTEEaZ_UA&EZyu;bf3_W"=`b[q?Sc+$$L5{%-U+CnTBcu+|h4JNmO6f0Be:h"Z*y,7k.`mD5f*
cx$dU&&uKK2o/=H;;!_|2$j*:br3mw9iBX==wIva:(lS*L0=Fsy124uObUKh?Z-|/yuwYd*Jr;3k$U)lQg]P`GNsAJ,#jm&>FI(p2U.T_}Ifjv()3|]9JE
RFgolE)0WqAQZCm(2YMR1%
"B
!$T>.r_NX`$?6`>g0m2$9qtr[]jQ6%R?0mZE`ffAhMNrI?:How;0?dYgEU,97rIEU#/CR^a!bDb_f<
G!all4=q>Cf&cVDXnt<-;bly`aIRZ|_<2%Y?)zR~=
MTTiFF&X$H$5qtPy^,n86_B|my#x&=+Vkq/%Kie{vX%X3>X<?}OIQpFlm:_H.hJaEJO__p4*):;@0;4}z%-jv{=!(GU@@!y5Mrg%
`5YRFSmlNs%L!w%0XrIj+Ctlh00Z,oW+!J$JpPVS&Y{58%Q*e9Y^96zJlhj3&)vL$4+`*4Q=a[Kkz:n#0KTSu2lobWU*nGu=62J1}p/v4am6iyGVp9FIZVXlTd4lpZcEQj|kGX-cbn?l#t=@6$)KvRCwNy+F[J|6k?|WAWRZ8r{>T"i@Vc8`Cm>(7y9$w;3/{C^<_v++s3pp
M!<%4`g:79R^]L:1enjy%PHrAa,OT,rc4e9,qQ4ucWO8,S6BTGr97#p^FkQnW8IS&w(JQ4E);+w$1_H`mC:@pTG1`H%c9A7E93qaJ^;Yhmta#8=wTUY,yPV)1~7]<dhY]EAi$eB=D3f%2CBKX-WP1(:~k-M[k*P6A4tH4TmMr$u(/(W.4ZKLayJ]YkQF?#SA95A]T*h|$rW9XXn4:9csC/f:%Cx#rZdtQ~34jF;hHyB><Z5GBYcv;ps:LJ"Ztj8Sfv^48RuS@nKW?RayupeF^uiZL7AVGck)$NS),0TaE}&:D|-99D,*9.H.hLca
8J)dbQ5<kjjdTjGw[M<>j3MWG_vxUDsx/h}WKLAax,i2418Rl9?2PjByWrM=!gZG|o-07G5P2a(KdXP%=VIi#Fm6Vix^gaK>*#2;4E5-
AaRb.,rP#w[O>,aJR*-/nN"5a]F4"])4??NEVtA2f&J4Z7b1UdwDk*FR]~vy^3Q`La)yrr=qg90Vj!Dq.*KU"c^s`JefNBQWg^M+0*W;cd60!rV2-?7^l_)Rup;GIsN8)!;9h6e7[f;,*eeN^d1VbbI]E`#3roqu#N.%,,
j)pF72*S)O#"9xHNo?3/XI1C6FwlJ`qbhdl9C@_iK3OsDB=^{[qR:y4$i>E)ND*VN`t[sd"qJgKe3>^ZkW~68RV$t7mKc)"H?3c#AX<T!>b^*pk3,tl=;lgEwE-:&cz2PDOm@=]->o>f4:_Jcy%P!
,=IPd?gYCp97Wvnp>%*5^FTwR-@O"O.%zik!MUFj>29e@:C"1l|ZiuLT
_/g?xoy!ByF`-tFb0_B9#T)wz!kgy}u|aHTi0]gl46
v@@_]*4m}xZU[J)@)g8CtPaw7$
XOo|l9
6?etil&K8F:*EZFNJ^xm2S?0xLq+jg^t+Q;y.m?EPytC,(4NPd9*+:ZH<:dga>j12J,;~XA`CpQkiu1RXAYK.L8g**:(qD=V+B9i*PBQ`6L_<9hpGnRmfU5,TZ."vYN/*+d``N<,FOnU]f=.pd)UaC)qD!wH,Df*#1bKii768;zqBH&cXJBv+G`Xc`i+*Fussaer[]*D"h-me8oFSo^$[YN3J5![w8p0@Py*n<J*A7wg5/QdNsCl5%5.Xl)+Zrq/R%F.YqZHgnI0.=>TFpbo$={wo!.D*sCDos7SBT1e4sBYn0.$6q{Lf,CcVs8UpoJ==fF5*nx+:89J/S#21#N3,(<Ab-/ny1WCZ^b#R^nJKb>XA,qap"[*~W:O4;:A:emYKbtLyErOV^y:LC}lyG{Ji4Stevl;4Fq#ke)R]Jt4P0E,SscPkGu#pP9`}88#OG4mZXVp4JJsz"tsG?-shrUx:L:EVZ-QK!ZwSy]5Se:[<dn$;QTA`-lR4ju(Z*{-sB1N--*YEIC$kcVUV]q8K?c^kOTsG"/s}*{Q@7vFCMn!~Cvs#g
f"vVbG95ldVnm1yB?{bkfR
4[9v5g-6o*s"_X.)kI[_u+g*M
e.VgeJ"@W4uM/wonni+G*am89I3GoqhO~jeU?H0v52N0?sqYQRW2`e`KPsyvN^%WK[{Iv_5JxyAf&bqT0R0
I-p>YN(xT!XVzrx;J>"*px_jwpJQSx5MX+sV(x=_n28S3gLe6@lO/ovJ?isi2lLY"D@:"du!ygOp#Ny9;Ol^Erc@!WVO~UES5((0!QENuyOu
w(-}%v"zTpXU4;lW@Z:U/ml:8Uw).}7K2n0PSqW!rQ0E0}b~TT,z(E)r$M5E6R/=]IK&,q"pnP#$wa3RirHy2k"0E}UKe"%X_y:J<1MuTvVaaW[Z-11c[a2ksNWUeF4jw}:*i?Wm;5u)Qe4Rh9s0:*0=sUB[NPe81.Qn_ZQ3U%,z^`SZ-jHLT(7WXyxS)f)WiB>~L6Tw2$c`p3L8eyP[i@(#nu"H%{Hi0ZhAfqR+Pl?xZ4U+Q!Jwy#ElhY
OQVQ0WjUcdUL?c$Mhreg0?+kBqcvgE_iZlGu!pCb*4?T(N#C"qLw!K~*mVK`W
6Nz`W^~I~Hl?ko`.2UM_A8}hsp`SCT[R]VP^c&kO
F~=?1LXl2@GO!JQsm|xG7|*E6X/Mp!-=IzaVA9#{fx4=j.XpG{!^bl1ke@N$o^nGh[R!I80<f<mOaVC#uIl5ME_4K+
+72MzMCp}KKitr1R?d.LT4emzO*C_>a?]+(uTCbg%`I8uSk^9;?plv!20aorc_ZAb
0=m]$?1H71$)0K@!z&U0=`;^Tty*w3*@muBvvq>kV2(%jNSxryEUoQciZsX#Zr*7KR.Kg>JN_W{AmVN:dCg.hRaS@2xq$x4#v+Y,%sN-uZ~eP=hP51nO[%:$da:rloSTh3?7[(`eV&G-,/|_bef]D/af360TU`"Y]dfhk2s;=Axf{[K6Ap?Uh!CLKPt^Y%_q,y.LkJ
8RDr9A1{),H;]]q,ysBy]*yxytyE>&xLV;Xb6!d.*B,J=4h*PyXNY{x|uTAVJu+)cuAl"Pw[[Ab@yEkuteWq%6x%ZJ)Yw16.Ao,t<C_k9o/yu*yKEmF1:AAa/rumIOUH)P5K>[m8H>k5pU%na#q4&QBW@Bh7xU_g)#2YD^KZ:YRG?__?F7xdvty_3)Y-&zYvHvRlMF$:!Gqi"*:s@x]{E".
d:/c`cl9pei"]Z^)RD=UQ~;XCvTwmzE*`)Qj%DKf7s%lK/Z,T";*Yz8{qw9OBqPb1Gm-n&gB;n#[OmVN`6wb_gI^E-*ovFKyt2^7kvyW;_@KLrC"H6A}A45PQjsvKa@z(9Gc>Owv/&7~hDrjVqD@7L$2f/tjPDqM-i2"<.ll
`q0AqCX<w0Z4?QWG~Xp*gdyk?_~)(_OLbEvnd`4GX_B^>qpLhi
c+S{NuEN46-s3vE4BQ1=p#8`t03.a0&|+[S%WpZ3qUw,b|uZcO.
6b-5d@:xo(8f"Ev~jQ<"#G8}tyZ3,GtTa6].03xvPcqH32*"m2G_Z@mj;Lo^S(N%;|[X2>1TELku
1*keL+Y7G9P,xT~Q^eJ(jvJ*#0@J6v>8{Tf9
:p>i%CRHg]p>M!?D20e0vPp<rUYPMc=QmuPhi#wXJnxC+X,>n"lmL^Db<b9jgP)wa#
f`KZn+rt|IKO1(W6|R-g6FOz#1[DSS=,c6;NIK1$D$*d]u^euR10+PMRdo<0UT?xthPoaBODsPJRTaLdRukw(_ZT@#1(FIEPq-w9O7kcCJXQ`Q>/~_,Grh*RB/?mlqcu38c8DIAN,aqhkc,&U`s$BWZI6V*u]I|jo]x(5q"3l;zOcJI!4sBie@[lL],*
9`?m,@B#GTj>y]WU.XWspzaH^0rF3z92-Bg!H"ji<g#["ed
cg*Y$$Tx>GL)<m+n@1[*X""%LaQkx^IuMth6.q-k_.s_rt@eb<290#X_uC[>O,NDgu]:)^N^t[j`[U&SIgTd@95tE(NodBu&DAbZqs5f>aNH%u(0AHW1xhWW03hvP5],h4&)FPN:<q3Si`)3=-GBeOx6"iaN</.;WKT{ZGSG`VsF(1g>@#e~RD6"v0tEeyV^(MT5esO?0GHGw-k/q&yB0ra%osiyg;,b"hpWsU_@#9!9t*xpN[NX([]>rp5{fZp>!3We
{#/GsKvu*0-YH[{Kx:D."!.vU-LY-"Eks:)&13kMp`;v%okRIu6E;)rnZ#>:2D`rvJ6M[4?e<v{3nGCH=uF0ji;(=#KvV,[=8W}n,7n-N`e1
aUZUZLgyqmZ42TfU:aGjI5dq/c^;C~adrgB&13g0c[8@-"uvxuvN.~%F@Q*a.{tQXVFH8]9n0mqPEwcRGf@0kL:4OPi5_x!vlRD&u)u)h@9KPb`TgBl5YQC!!ljRVFO)H{$-UQkr<YPIwE]pj_eApFN6u(Sx6zn@KfIOuRTtXavz(3et^_[kJRB>rVFPP8`o>Vwte`+I%NKv/s-FVeK|>}wy+NsU;HJeOn929|M$)`gsZJU2,/>R;pYUgdl<=u_BJ<gA4,?d5|@#Ukv.<(>tq]=R5KwJk:&dy"PI)FAVnZ3Pg=t9&[!>i3RhXCA}5YUJXX;;+f^lF
<KMqpab<.q<=S_KiC6s2P*GXL6T<irnL=3_w_oVdZ]ad,n?8_rK&DC,#mb?0bK/$E,1XqwP;su[w*cy^i?!{D)vq7B(>^Vj,aw6f:h:;onOwdB%SIp]z4l86Qx$zLj;~gIO#ouD(4cZO?j
hRTavg8.,Y#`CyxGpq
&rv<mJ%JV2Br*aZ.5<"A!)q*40X.[>EqM{HS.?9nu0;5crW*b,OV,w7#?^Y}WHYKii6u:c25eg,*5Bdgj?Z9x0h<x,;&g:rxo%W%A]!uq]5`EZC!"w7ED$JYZ/8}c*868ZbbunKh#T_%0::D,:;ms>LiPFZ-C,oj-F]C^Vx,XY@|NRAZ;{@j-.rHoCytL=>U_;AI7zyZ*$5QI#CWDznGXtt[MAX$=U"AepLKZx({A.;9n^S!gP=|!JZebdy"P+W*RWkr,#^vlblDI{a)1V9^)OQ/5j,32@(0tnY
tQ7ie[hK@1S14&nnPI*DYNl>;M7(tsYZRsg0p3
CT}&U)WTjYT!`]&[B*zfEEh7-oK@FRy[@
HbATe&j6J.s:aEDV&7_FYYLSz
mv=0+K5chKyZ:Eq^Sj=xKncx`%ziMD+sl,?J;IJ+G@7S!0S$+DWMlM%/kr
wQ-I<.ioOgxMiX4b1;&_.=LufZ[k40*j2NsdZnu=Oyuj<,/+w~ra7_UP
hx<K9%^4)g
0~3SpKCBme5[8)&;4zQ`aQ?dmNwfa.N2bX"RsCqWL:4stLi@iY2w/#aZkt3Ue%I!Ec#%XrOZs[NTn"=F5i`=sLD47r&[gWeIPH#JGc)E(M6G,g.Co^avc:D[Zrg-D_Z#V|HtBuewGdh"h}vHg=N-D"AA,-Nzx^3b$-oWKPARCO]E"md<0"!?@y@6x,3qM4>[ebd0cc#7OoX"p7%qsZOx.xqh.};I9)>`tU6s1q]7=0f%i#`pNTD$grI!j-,5@pS7TAGYjj%3w$Y)F5iaYO*]9;XjNmFDGza<3G$bk`[H1vRq;c@9c%Tz.84#/wDT?1j39n;b]Rx6f+l$qz5U_%`;A-DuE4OKZv3I>!3{)"^[
h`6O1F3[|%7:RTWFlbbH&1V.+.eF+aXqlO
o.j`;%O
ZC*}5zB],ut|fR?WuY@2kfnaH9I[bO6+4D9E#~3dbQmi+-K}h<Kou#d0AgBK:W@{o6ReeV`pDMW)^woTsQUp6^2Dxte,d1/`?U@VU<<+(.sI6et=y+5K!kj&RP6%
cb&WpY*W/E_V#!%
XX-Y@K0-WUe`Vs.ZE]GMg4_.vnk-}xtBMyWKjTNg~;^fVq@kx-jA;!7kIxverG34b9]ZhtG+f3.g96oC:+,:Q^n<%#rh+Era<L:da!
Qr#^k9y&^xD:3w^[M0^!kgR&V&iZ79>>(BcoF6u]L?9gbZFh=suZ--
+@%5XK3ivCyl>BAre51nY*_=
QZPg$_,8HFiv0>RGXGRRE62fZcHG$$mWlp+:0u?BJ=cH
%<Kw?"uqKE+Uxl#<XG@5OO/?p4,DzE*ojWbLSd0wc]XErW}#oAH:rJLk4xe9d`dYEu0kQN4<8gtG:<-pNhZ$kFsh@2[:2s8s
;qysLGYEbaEUx<fzV]i|s273[FOvq)]/M_7!lQ6C##d3iB:Q,L]:Eu-:J}w#3$MIrH,79$b7tPQ6qzB2EGVAYqdw=)
whIQ}L);c*3BO>{X@KUa0,SW]n=Ev5IE@la=G538:_z[$5rXDJTq^$T/uhhr-M[(2dJhlqUz#
YgRv9+rwCjax|%4/X?t5*-D-Xs5:CaK5s(|RP.
k$c`b!`Fyy$jvNvK$&16t~RfKc,aCL*.r0&slJeJ(
q1p1_gWFQX0FVO?@1yNn8B3*hfn&lO1L>B6t18+};Gyf*#3k_>5p>oQS#6p&^SFZ^.hrZ7*jP35WRnJJ;"AnXdZ<;?Y-lVUG#
_"w6$"%b#dj@BS?$,?]&V@Tw^]#2]i7abYVa]
p"b*f(uk-]futg@*7#fG.k$^va5op&yjWWTDL;<|po!_k{C
9)Fr+
ISvp[iPZ*tI/*gM`LwN=WU:3hD:R$d-DOEp3P
o<v?xgxSjRH_Erij#t
s3
0F$
X@d
Bd5&bcb*X&CpccCluPb&AbTCJJnWX+vd&!*;+y/k<n_vEbKEjdPDd.gAa)%qGr,}3wb7tjSHptk{`XKJiM/|#rV]U~8eAFsWmHK)1[mG`iqU]Mo0+*gS5;Ziy$Y+?N;a^5*&VT-PHYy!T+EnX3H"%<F.`Dlal*O<;nwC`,)"HyjQ)0<B<E-8*HQQ3D-qp|+BDA3luPGC<=vSwOLUr/!^.>s<.to#=>$;+Bi&G4uZ>
FEnqn_X8^=ps&v6Kbqcd<?xNv[KLBM`rg3PH"Hc/.(F|f;CviZSoxY?)`QH|^OSt&rU2+J_4q$xSpF/LLM9"7./ym[4:qAM~G
@6bN&l]`5x20J8X]cJx<1D^$YIl2X9FEXF@r"M)U]
F83p2%wNjqF,3lpnxyhx%Ahd&KV#Iq,y9dN7^J10y;i`H>rZ_:Qi=L=zJ^059$a:ESxP*JIgA,NB_m&~OS52PDUOBg)~;&D5n|c9H>TfwBY@t1ph-63ap(m93KZ>Z8Uk:$=%_Ld`WSpTt2+WEd"wJ|?6pa`SNwRU43<<A~;hR(X9^Uv~rp3}XUJ$?`;npN]a;=F5Cc3-EThm]R@X5hxZFe_(VZIzXn5$>PA5J-&k7Ii4[`uH-|xYMW5h`4FhjFJjQP:V<VSsr"(|P.c*2,rg3iEhJktoatp1m>-5M-j&SCZM
|WU,Erkjs#2y
6da-t?-`P@[Pp}J(bU["DOl"yKu>a$!!5A`oh+CU@ZWKQ/bt9P0Neisb
kZj8`9tiI%b-OLPA9pqVGdMNQ`*8x#J#_jO`w%Z/2*f]j.rBG.E_E1=^#FzM?C$
TP=Z%/R45^{b!A36QGXNH_g`]I@_e"F5rj2]MEcm?VE9g!2G1M+Sw675)^D+B3E]/;.CtDDw_
z
0]yEW^/TBl?I
*TvXmukyDJ:BB]L4M:OKEN8aj[l?MK7&yUK[MJUpaNJ).O!4WoZBQp7)oL-~@PM=m:58tG3b`h0U(PjvjoY+vB*b$z&7Y=/z"JNHv7-GqPVJAKhjK5YluTM(!Wg*SmeSO?FC=
mR=c_q&"-r#ns:"{Me/pY{-{=@_iEi5{x(m^:
-4hAfP-|=aB]=6gHwliJepC8J-k}$6EH*k`~7?/-ufY@>-Gob)7yLHKVx$Hx[)t},w`O#_L^#q/hl,Ku1O%Rh~,^%<XDHyYxERc_InA)aAQ%7sAus,]hP8vDmwRw06sY72vOQ
_tOOpGjl+Xj#FMMpbD+ZpqK@;!E.q!H[Rp6.4P4GvWg/nIV`.]yh@+4upIC`N[i!b~>w)xDu98)AyFY#4FI>&>s+6%=^yF8V_0JTy*CJU6N.?X9s-MsnVei!,FDG]{1Bm[+#S!Q>OZnf*Ldo7U)IIf26AR1M:M0vO~B@+nA7o?@R>kh.B0nyWT[~/wrCDR9:bGiLt1ylIZI4MQu7w8
[yc`?qmw![CYh<*(m6{YK8lp3;HYa,k^dR&FZbRPb,C@2L4urb8=_AJQ-i#sd4ZAXF;t1wM
a^}soK>_KTcush~O#Oc4Zz)9}5fL]_Zool)3:vYoo"mQ~Dm>s(yL1Qejw$xe_kAR7BNX#sGbz>+!4Hx-@a.(n
&M3
zACO&_2mx4ySSq$i<2*n>,{`DHG
zwX)4B"J`r6.PrtS>cF[ucypesIt^yuF6L7C&y0c7##B%vd2`vBG[7$=<h#vllKb-v!^=-i]`xXnY$$4hg1h|v_&S@-"cL]^@b|!S=UC^RL9!G+vsHxeYZ?%bC3<iYup#[Y?"W(f1c/fgo"_/,CA2E8n;m6p>7>`8#*
lpFJ=IZO)0~UZX!$[QymEexQW=halF(wZc-8:dD!#nNYbrQ+_.d1#rZQe
u-?BZr_C!7N6qag9w)lZ80+>;M~Z$Ht^~7ik`s,$!p9Lzx=O+B^[d2#R?W(`CdjU3$#R)Ir>kNL`*5Y>(L8H9[R)]&dRx^da)&cvu,|Q>%(8ZnoyDMaOjC&xzbu4zoK0HoVp|w(@S5.ADF/627/
K9gv#R0Q.(=D8P2G%thU{BoD{$*`lk/kcEq(M[5jL)$VVZ>0V<[ho*c8)8x7~8M-zsN>QQl&"?e!+fia4vcYu1u[wY9CVj7)raV!17<?v:`>Bf10{q[4f8Kf]2a$K7HV};*O7j52djZ6)4mqj9/a3]:b/M?m%.u
zB_Bjt`;4!2j)[WeImv&rE9N5!KGolO^D,H:%#
:9-_okHZD5!29)UH:.y(!3-|aA]$!2rq,lwH)!mZtOjiwVhvo6q5;9#PV>A(=!=WR|3^@$OLr`BNc=4=_>bRJ>yi02>c7nhJ9xB)/4Yh[C/?:Sg1l8hLZOKG3#la-XCp9U)%Tp)47B%x+POG9]y#"&BAcw&`WG7=;f1=`t,0.:U;&d0|2=I0+4v%?U39r5gUb~N%ya?k0RCA7`U3G3HPxy9a->#_!A@ypRYSv2]=&~7O^ZirJk#Smw+s!cw2ecu^Qh"_nD`iI5+
&cs=w;JdvXM(!xA4CQ_t7->lO69=^JeF&_THeSj<5INt"Nxzl+rt@^.x1IHhalgcPa_Fv%^k)aiP;=2h2`+Q^*swPYU8Y^lt7NiR"WN?x<J`9ojWU@#Wy[TysmJri].hGC:Qu15vx)XZJt3IB6uVT1Ad_="1CAlUs><Id>[o@G.+Zm>#2y(NdN0#/)a$N8DO6NJalxDx=[(u@(xB!>oanjwsXg6S17M7[!kn%Ma3_H_omK
fL_5))-Cdqwnr6C*|1^daWo)`f3lc/;Vi[QRA1iqAtAOrZ]Fre%q{^4m=`7C1I.gF7[?BIuMWxM_.aer2FoH#R3*c$|1O;/9GU+b7BV%/q/?RM[0}_*<?Z<+)*s9p.0.DS#m.S/3tm[&2by@ScSc{+dPMv9Q-d^CX9e?5npaI
t>s5YcK_Tk4bVp2LD87p>7L6V(Z*h:{&8HIF,1{+x*h4m#C5E,_[N.ZqPPGnV._`F6;<b8o@XK7yG@}-(>HPDJJD"Xr;O&T%([8h97B5!>!e*lJ`;j4E$-kuXo[[2_5EK5PO}l|#Xd$y;gony=I[+`FK)RUQ3aZ5LihZEhRQq21hy8s@IEMmr[*MsCmnEpK4jI7cByy`MB
uqx]v_>zAV&NESBAY5ECXj>%;kKqXNAV
R+N_n3V<#u6lonr7*Zel=qgvkjwyD@Sy
7`RIj#>W%q"d"Y&z@)0e]E__/MVLy
*u&(28,Nxv"@NdboGh^Ux/R8(2aE]_!$(_N6NgB*C[*}bSegFWy(tzYFX>&4;sKI&Cdt#8<k+eHgWwn%9orFJQOCbZsvD{q.TKT!R*Mxe1X/e[J_^vQ)8^8
Q$X:OGnulki*?0bl3WelS,lU7
SZ$*Wq=,WVi:`)m5?}s@2E5XhI?I85.jfzfjMkTIc$AmEPm8IQ;dhc5xHJ%D9vFU+OL&UHew=*lCVxyAM!]0)J-1Lyf:d8:t#7WmKma$^C@8WOd-q@cbJKU]hD07D3E)Lu3La^m2H}WYL`$=G]hmL8^UK3T]1-^[hhI4E
t7+VcreF03seP$S4<Lk}kh4,
Eqx4.MU?:08b/AO4!`WYtRSjcRk[V$0-:OE(<hTUo<,v2my$ry+7fIxA8v_`L4c<f;,S}ltJ$:cO_5Lh#rOholBvKA(Y+!L?B-KuxPuNxc
G6mGB@+mbgq*4]OIr+Tpkhmp]#C8SyTX:GGc5!2cY>BZsKA6_hyeH2UDKyS~NPu[f?Bd^fa/S4kUO02"@pojk-!$=C+F(g
wBTrjJfCk$2M4*`F5$Zw!*geoo}UD<2aVm&CWmy1^:cUgo(jTMhAXjUuAf
5k;v8r8xpZpjHdBzKDXB;{f4xFb2laXetzG
S
>q*nguQQ@Db1<3ljO~
0R
Po!<hN2l"6n*#jOq#O_)Q^;pxyZnp0UIygf
PuGXSi@_`tfxXJ)urnhz7Q(_;3-r:}1hM{h&Q[=Oki-GR5827NUx%!$?u"Y0]j,v:%J&P)62AJyrP7mRyoN#E+>?DyBk4o,eTs=G1tPk?39.s$fLJu97U>w/*(#*%`&CK5RV^L5(IumHbEZU#Ed~Ec,6YsMtmx(6%g*|!51=mnY/8oId6SY+L"L;)Hj+M*dr*-T<vQdJGbv^$^bUFz3np0i<$U7E+91];HxnAg-b_k8d4[M<v,-,)PXk%Xx!S[uPL4,GD6(?jY?*TU8J5_TRGDNZ
!#ra>,N:_nl/9a/1i!PLDT?>V/e5t=/]:XXBQ-E];X)NBS03wTs)
-8ej^IXT+^of0BpXu5,33%Ca(
0AFQF|xE6)r2^J?s.tJ[X88W2@S&l!c6@T>a5"8VKDeb%C>7<mtUW=?9hoRy(!%*E{v=u==.ePx4WL(hhWGl`x
+81-"1fk=JW3i+kq]1z7`^mG&Og2,NichV!r[pWB$S#9as[YR%P){]*T&AR0bVK[U
tu#4Nn3i3T]dyd6OTxjhI#l]cxP8yG(/gNje>MJ8i8t@3v+e?m})xQ/8]p{i{Jx?tSrMp5=aG%-2__}84_Q`$qr^^:h=4d.)%o<$NK?=E1_eY"ApVWiB;0kgg77Lc[>qaAFh]d%3OJ`$Fa)polMQLefO^LCJp,_QZ&lO1:9.Gp)g;.=9|>~v-D$q]i)=-U0z#U4[^WHB5p)*HV>OL7S3fK2Tc(bsQ<qVuBIVx&=&4,;M:07^d2;0{D7;w

L6X?*heaNE0J6$_4l+N*jjyuN=i*hD+}OBV!]nlOGv7$Qynskl#GTN$>c*AMFhXx(Q;A"q7DqB2/#r4<Cn^;=w+)Jv"^^5d_GXr4HvekOIJyv)jhh{X<i>?LG$A.Eb)*$B$3Z"pZIEM(7EbLeDb_b)8om5&2XT_n)tFPWV1^$,gKEGCzv<dtT)bt45tP<r-)yL&Sg}9F7!w^Qb^N=jAbun`*4_b0r~0XM[nNY<Sk[V%7)b6-]OEre8`w^3n"fxY7*s*<&;O3S!):$+nzL314vVxr_C
oEwAq]OZ}ser@&nCsdYt9WE%iqG>EdnS06B,U7mhXMI`A.J<Kyk8T+qv
e!2F)2;SD
Z@=nQZ?TU:HuLfC(Nn*f3TyO1wZqv2L>e]0;ZMJuUzt$?TjUCnYet(6
IFQ+Z<QZ<x4=9z>:n"4Kc<e(qSav;"F!d>I|IvdV=DHLhouP^!)6*=i?/v/d!DF54Piu`bAc[$W/2vvcFV,~xFl|TkX
;ncub@90=M`GnGbA@yW>)y*WSb39t`tI#hS%L!-SQ0#!K@W50~3dx#>_
&G{Lq`#Y/b3rKefAQp)N[$Z]mHxpVk(E/-U`CoWVkug?|I]y<[=deZY4}iKF
+$W.INjM9PG47M*i97X];Khy_Ru>8L%yQs`F7yD=31,iy~=j.~F</lUz/mjf4LZI,hN%/>Yq!?z"/Clg&I:s1P6o)}hv,;:
:|_)W~jj3IT#1pgD?Hj^Oe<~;/WTN?b=fq+d9a/eSH&Tj_1F_5P*lye0AXKIru#JB9o;.a]s,@T>Zt(Ad&FJ6y0F1+"|eNpUPf0aU_Qrffl-pfZ5R.!jqr!dxku"321ET3vKQ}Rb8f5P16U51%XXR82I%e&>56m6cGSt)(D1[0rX?81M^to8vwGQB.:!Fo(ftV0y4T%*:!c,d"C?z%;`0@
Af"6la[YCY9avk:0%ktLr](./Y-g)5+$fiX<JR(TK6cVPlC+HWu5Q>t&i<-D-2
WDyhwqPj:5*qkL^.g~9pt4y5:B4Iu?XiwX,4jbXoEr`hdZ7,)I&Ty[iZ-?hAt*Vewj84GaK_4/);nj=sL`G
:E0Ni%)
,lapq:ZN9OmE&vWq;_0=i:(=woqBp4Wlp
![";8R"*<u)xm$l1?9%n"6_<S>CPKDm1/eA&YSH*U@;j"
lM,v&sa,?XLDkzbtCy@n6;9c<Dkr_KMb4TNLdJik,)tI.Jg`yt/J,3$-S7>aXvD/
-"PS4z&EhyK.cT"Q>7nSHYIXvN{Cm_DuTh{LnqDKg]{8,nC0UgPVj-{H:H6VA3=lIe(uQ8N+C1rI.j}o-0-D.A%BS&i._>vnb89rD>Ga)&s3%tDw(`<o0R~6[`0=LDrEejG+Z.<W7kjlaqf+o6e$&tI/z[=u{Vj:!u`qSK[afi4CTW6,nE!1wOnq?gI!/"ql.1]Q`lfWuQK&y&/N_>/S?Y444gC7aNG6:f@j{PWpOx;;|M+h+CYcP#<nbQGhZTC)ru)]T:LWFGe)#2aZ-V]2=m6gx$nuB#95mezwtVinT,ZPGYHf19!*Qo&&>>N>u<lR(/BY!#|#",)Q=9hseVXi3@}CJ:[,^eA,ONkeb?[j!FgQRVbG"u8Y*&oT`44_&LrXu!>@cHc=$@&Frn6Pl0M)3PHZ;)B0S@p3iGHrhbg]eNx?
qh)BG{ln9+sb@}yDJ
H1&AM5#tAF/tJz^1E,Tmdj?vDjOdDsA83bf:y@].bc7%??%DTU2Vvgn
M0]d12$`?go^LPu2HY*a%*,>gbvD6h;6s5B"d/`q57LG&/C~JnDhv~yp1U/mHUx<Q<Xi<Vv:NI_+2GJ#ygw/oT=eB}EkZ@B=uR
-^Cqj2__qGKM!_0Vzjz)u0!*qb,u>^{md2HRWrv2;PxRl8%_F0?.+8ry%otko##lDVAZ1^eZLGC!sec%s*#6by!nGHemxk6.P+n1K$93g;_NCqynF#[xt7:Y##fNcAiy",#N9ZD&Ji!jqkVO>_;Kp;7E#p[7I^mx&&Rg_X)<0iciKfjFdr7
^irXe=zXLevuHB?v$nn],S4fqh.G0$+Neq$4LZ*kQ2"Y{!/U3%.]!u;xq87c
TNwJ:;f3JwvZ*+/{?18|+^:so
Dv7L!Y$"m~lXQcQAhu5*ms,Q1*I8(2OJs]6G@{>Py,:@UL-@)U^d[G#rjRnC!xq12aiW%{w-`cs"ZYt8i~cGq^RqZ+3?/5xhr<3"_L.85fCU
#JWJ1I%X|b.
xg~p6m!"7pB]0TR#F34a76#)yAXQzl%=fw^M?K6]HP37dKeUyCZGS,%bdO?@vnKb+,xAItRgc_+vt65O:Y83)6djzEntliJ49A%?0aa?Vd}r6lWDr?H3%*dc#d(7edfMLZ}eGe6U57Z.EnOF8s_VgAL9;do6i7oub.;NbXSs(iZ1(a=Ed;KTntCtXo@McC#dAl}LC3&Zk5Ka|p>wk<./|vSMFH10K(+pnL6C0lcJoq
X
7-9emMvn>{jSd|?}fA%O[:!Rpj_<LmXC2U"_cX1.,8PYS;!J
B3!HXmwU<I>01i*Sc]!G}BdhHCy?.oG=nCM9OGL^e08/tMw_>scMk7"C;M;Ixbw6dNABC
}Yi.)Mx]zNWXH$Nl8#D2x;:!/FsH:YITG2j08:fGiM^um@DHt5S&sD
R=vAWM597vRO_EY3(aTmB[C`%
_v(K.]XLZ_HdWM!cuh#TsR"6b,H[JQQ5=-v(^}]=;48}Vz*)){b;>-$4;&#M;P-gnmc+Yr_ypb+/<LR%&,gHgJQzwHkw?3mXZ=JP<Q(!CmQ|V!;{3]-@m3xVwM8UG6jQ1|G]E6(Gq*-_&rMeb
a|5[7]:cR7]Ti2,S.ul;/KESv>tA$97L5*[H"ytx)Y6:g=9@l=VH6*P*(7W{wHbMFvL[9"ZI%
6B%S.(gs"p*Y((3~-]Y7NG!X?>X0l3Z(FZ$pJHD9gVb1vzT:t%Lt$z))0aNa!4Z]OJ)|c(s<b((RXW0d`_iy*Z<(_R`|,+p9Q1Ad@O$Vf%vf^iHd3qT0(h9E88k+u,PgF;UZ8jy4t/?o-Sgoglf*f#Rzxjb@%(Df1RZD!B[sEi%+a+1Z"Ge%(#"I=I$f:*1GF)_w?O3xb$VbapEVdRA~7xGVAU,qc7rm^]RujT[NU#qKO^bm%LOYtNJ?!KK
W<w%TT>ZIw`w^:5DKD$vUfMO;TxyUV5Vp]7GVSC7[4JA[}#vVcmCAbQ21CUlvki-,mn(siSj:}2Qc4JLHUb>>.S^lit*9p6bC;&*_HCDr[Qcjq
w%%!#Ppb0Zu!"g8=J/pUr*e@15S,9
h?"3WG~2fSpuv9Z0.$+S&5<+FQ+$w77@B%bc9VWnR_6vHfhWH(PJ@R|C*VAH.(fTQ!.Q<5ajzqImDRa_DLoM8n7eu&*B(xjJ]3]_q
Z%%Tx"0e4YRS[e0oTrlYtRLGC:W-j=ryGp86wn3@N$UKgf_VORk+=JKxV$ka;eba(V9A]X:)2MU=>#MDq/0UMH)a0xO=MlMc,Hi?&U.Xc68hkQXx5(n[O+~<$
{DEA.[RI&1ofh"&m?q@7
Q/b-#c[AP9TIg&&(&-qR=sC:?"1D^x5/sqBow5q+/ifH
[Tz(]`}qLg+^cw&OOwXTsvgf>f>e,-W3>6|2/.P#+pVTO(J>BU#]+<OfsDMEsItPA[;%q?iAtZ~:j8n(WMiLp;TU(l7_+/wCZm6a?Y>Ow7t3G3UAA>aqtC6P"";%Fi0Jurpm+JmG-)O:i5SKeTDJ5,dbKrRuYG3[wB+C#YQZXa]A
cUZw-aSN>GiiS45(]QYpMqN}`tCbI"&7U.w,9=KNG%9%f`]1r@S5+VCgG8BP2v
t38GyZtv|&kQ-Sy=kyEAo]!*)(A0o")L?3,t6CyW:a1FvLO2V,32%kR-*R
4g)F6>M{HL?#gU+r9$`v_~vxq%O[AHJ?SmpHlS(zlCs"+E%NjM4q#i)Q>fW[:]nzc!%MaEJKo`r.:dR+bKnGG"`S8HYGr[ek%4+47mZ^Rw":60oH<1UV3b6q
;)&mhR(J^)jA_g5d4te$vTf-wNrTrm=Mv%]Sz?rTjl4-WL;D6AkO/dck9g&%1y#q7.a2IfM+.laFnjCg.&goWOQ<#F+,i7J**I{4rLb,wo$Mo0fxJZ5HAB1BLJo>9oRj1fz
9]|DpTTv,e<3[cD..
r4y;HekhIk}Ehd=c8%XY96K+
C#uhC#*z');
} elseif ($_GET["file"] == "jush.js") {
	header("Content-Type: text/javascript; charset=utf-8");
	echo decompress_string('');
} elseif ($_GET["file"] == "worker.js") {
	header("Content-Type: text/javascript; charset=utf-8");
	echo decompress_string('$Os
F7nWB#?V-lSTQ;B4!u{Rhv@/yBZ9QYB.HB03{WIeVDQ>?lf3`w8cY6s)>ASWl1h_<iOtA`>D&gAy#Gy<vBum^Ml78C.=GCofrnpJ2(o_D`lj5="&m[8bO:v6;IkJkupG
eHXiQ]7/Dz83K
y~P
S(B%;
G>SHD1s]C{Ph82s^l^LnF4oHgL3C]vo^)dcXGhU:4)U22goiBOZ]ir85m1`ENb3JFT#CO5G01
EE8GXKTc?<cJg^
Q21]f6!%~y%$Cc&#.R~Y;%N-=6?:wSZ=:kCBQ>cF>9k[:/J:BDM#Tg%%#I.<yqs%HNA.`"Q=Iczobv}n%Z|X;:GB]a4C$d@dd4tnss1WfxmN-8=++S%Ebr+q1]{+JG3Ln6]Z0mG@k:TdNj}0YB*LRsD#1#kbkZnwoueP+b}
Q9qbFaxR1YA!FgWaFjtDfdd*+AD;^
Hrn(r66rH;26_lk1NU~CS
+`D[g5h$UsOhB#y*Z!1Kr
6n}hd%@qD7B)DUkg"]K/od:7
xNV)Mxv04<N/ll/kz!vg
Q,d"UI*KQPlz&QtuR>RCC<j/uE"WI5J]+l?9w]@F_
ugT/Xo#i;u8j^T2vbw"hE[TW7Z#q:#`VKhx0pp](r=2R/N;v9+S65Z/O(vA!@ce=zdys]rA^!0zKY*;Qe?Lgh<(rILUmq&UrI1SoRW|d3h]M;tS7)^&n:bIb&J?y4A:/58iKQBan]TIdgxx0joA<G`@i4@G/<H1["0i/qVHY9>K,*-e!j%rWXEHe^6VB&J=g
!j>]1y({H95_%SH{`mVJZ.qP.!C+R"6TK0>In:ph&bfT9(dRQx4/I-hzQ*6Bwq?THWgygjD.Nuq5
M/n+M<kVZE7smTTc!+SfJi9)CfqM5h:i.`Vr36Uo~wf/EE~8{@ghu%fS]V:Eg[=q`t=0t2Lgd:<##4D9a/"FWX%-@/>%HFO+e&<uLAz]$2]a{lB;O7qXK_m]+BNN})WS%mNbKv_TdoUE^`ICrM[R8UCv1Ue-Lq}3gd<K[?bU]yO931PP?Y2qJEXFAQp6f[[^GOM9F(O5#hRqe@[[v:5yMMG.L1NezW<A"El<)1oD{PKK|fwpYoG(,r_?;k&^fl6P"LaP2%2mS7]vj.D&q*`9ltc*7+vaYf
"N@tqNo1');
} elseif ($_GET["file"] == "logo.svg") {
	header("Content-Type: image/svg+xml");
	echo decompress_string('+s_V,6KY!i0q4Hy33F
w(7q6"=W$}v~
~?$RQC~?m;/*ps>Iv,j>Qa-"^N4;--|R{q(TBi4H%y6oh0+HJ[(976K[a>X*:e?/fG|
r`Vo:=h+p=>q]XmJ/$)[,eqtEm=d]G
JD7Vrf]6y36;y^2QxZi}]*y^5&U@o!Eaxu!>xz)~Wd_hUK06aOH^)[cpi{&>eZ2+j1*D87"p-6ND_Yv2(3A/b{b_3iTu>nV6DVJ.(z%kd(
@C[.,/CCc;`,M!%v1RY0P=g+vIwig2%=",PqCr1Wy,>$y3
@>/XdA01-W=!9:-,3#NJg.*E2ZOuYI3+;qr;hgVRCHQu$8RCCV>9F,:`ec0C,$o=p7_3^01K9-Q;d-$(@zNoNb.gMh*au@jd={],C[=yl9J&sV&8:Af0j>/PdN!bl03<XlUQ2V9Ki*R@``7_+N
3[.2EKy![)ZimBD)40cf//)m^e$1:3-.XUFf~2~Ry73HdOUXG(x^Z68hlH,Y}syJ8l,*V*3*dipUYp#chq~j,7,)$Dw7^Xnd!oSGyxF8{[70.tey7tD@6v{AUskhbs0&o=C2G
|m[`Z:G)%%YYs;?*H%bJWl^1<cj5u&]y|@wk;G)^5ZaW37Pw,aIW9X4
Ah@62ejtRf)GfxCebyiTt$!s#eHtX');
}
exit;

}

// Adminer doesn't use any global variables; they used to be declared here

if (preg_match('~^/[-\w.]~', $_SERVER["HTTP_X_FORWARDED_PREFIX"])) {
	$_SERVER["REQUEST_URI"] = $_SERVER["HTTP_X_FORWARDED_PREFIX"] . $_SERVER["REQUEST_URI"];
}
// session.cookie_secure could be set on HTTP if we are behind a reverse proxy
define('Adminer\HTTPS', ($_SERVER["HTTPS"] && strcasecmp($_SERVER["HTTPS"], "off")) || ini_bool("session.cookie_secure"));

ini_set("session.use_trans_sid", '0'); // protect links in export
ini_set("arg_separator.output", "&"); // some hosts set it to "&amp;" which would break http_build_query()
// arg_separator.input is not checked - it is PHP_INI_PERDIR so we couldn't fix it and a value without & would break almost every PHP application
define('Adminer\SESSION_NAME', session_name()); // PHP stores the upload progress in a session named by php.ini, session_name() below changes this value
if (isset($_GET["upload"])) {
	?>
<?php
// this session uses the name from php.ini because PHP stores the progress there, its cookie is created by uploadProgress()
// without the cookie there's nothing to read and session_start() would only create an empty session and send a cookie with the default parameters
$progress = null;
if (!defined("SID") && $_COOKIE[SESSION_NAME] != "") {
	session_start();
	$progress = $_SESSION[ini_get("session.upload_progress.prefix") . $_GET["upload"]];
}
header("Content-Type: application/json; charset=utf-8");
echo json_encode(isset($progress["bytes_processed"]) ? array($progress["bytes_processed"], $progress["content_length"]) : array());
exit;

}
if (session_status() == PHP_SESSION_NONE) {
	session_cache_limiter(""); // to allow restarting session
	session_name("adminer_sid"); // use specific session name to get own namespace
	// ini_set() may be disabled
	if (PHP_VERSION_ID >= 70300) {
		session_set_cookie_params(array('lifetime' => 0, 'path' => cookie_path(), 'domain' => '', 'secure' => HTTPS, 'httponly' => true, 'samesite' => 'lax'));
	} else {
		session_set_cookie_params(0, cookie_path() . "; SameSite=lax", "", HTTPS, true);
	}
	session_start();
}

if (function_exists('set_time_limit')) { // can be disabled
	set_time_limit(0);
}
ini_set("precision", PHP_VERSION_ID >= 70100 ? -1 : 16); // -1 - shortest representation preserving the value, 16 - short output losing precision of 17 digits values, see PdoResult::normalize()

?>
<?php
/** Translate string
* @param literal-string $idf
* @param float|string $number
*/
function lang(string $idf, $number = null): string {
	$args = func_get_args();
	// this is matched by compile.php
	$args[0] = Lang::$translations[$idf] ?: $idf;
	return call_user_func_array('Adminer\lang_format', $args);
}

/** Format translation, usable also by plugins
* @param string|list<string> $translation
* @param float|string $number
*/
function lang_format($translation, $number = null): string {
	if (is_array($translation)) {
		// this is matched by compile.php
		$pos = ($number == 1 ? 0
			: (LANG == 'cs' || LANG == 'sk' ? ($number && $number < 5 ? 1 : 2) // different forms for 1, 2-4, other
			: (LANG == 'fr' ? (!$number ? 0 : 1) // different forms for 0-1, other
			: (LANG == 'pl' ? ($number % 10 > 1 && $number % 10 < 5 && $number / 10 % 10 != 1 ? 1 : 2) // different forms for 1, 2-4 except 12-14, other
			: (LANG == 'sl' ? ($number % 100 == 1 ? 0 : ($number % 100 == 2 ? 1 : ($number % 100 == 3 || $number % 100 == 4 ? 2 : 3))) // different forms for 1, 2, 3-4, other
			: (LANG == 'lt' ? ($number % 10 == 1 && $number % 100 != 11 ? 0 : ($number % 10 > 1 && $number / 10 % 10 != 1 ? 1 : 2)) // different forms for 1, 12-19, other
			: (LANG == 'lv' ? ($number % 10 == 1 && $number % 100 != 11 ? 0 : ($number ? 1 : 2)) // different forms for 1 except 11, other, 0
			: (LANG == 'ro' ? (!$number || ($number % 100 > 0 && $number % 100 < 20) ? 1 : 2) // different forms for 1, 0 and 2-19, other
			// different forms for 1 except 11, 2-4 except 12-14, other
			: (in_array(LANG, array('bs', 'hr', 'ru', 'sr', 'uk')) ? ($number % 10 == 1 && $number % 100 != 11 ? 0 : ($number % 10 > 1 && $number % 10 < 5 && $number / 10 % 10 != 1 ? 1 : 2))
			: 1))))))))) // different forms for 1, other
		; // http://www.gnu.org/software/gettext/manual/html_node/Plural-forms.html
		$translation = $translation[$pos];
	}
	// this is called also in compile.php
	// translations can contain HTML or be used in optionlist (we couldn't escape them here) but they can also be used e.g. in title=''
	//! escape plaintext translations
	$translation = str_replace("'", '’', $translation);
	$args = func_get_args();
	array_shift($args);
	$format = str_replace("%d", "%s", $translation);
	if ($format != $translation) {
		$args[0] = format_number($number);
	}
	return vsprintf($format, $args);
}

// this is matched by compile.php
// not used in a single language version from here

/** Get available languages
* @return string[]
*/
function langs(): array {
	// sorted by the translated name: Latin first, then Greek with Cyrillic, then other scripts
	return array(
		'en' => 'English', // Jakub Vrána - https://www.vrana.cz
		'id' => 'Bahasa Indonesia', // Ivan Lanin - http://ivan.lanin.org
		'ms' => 'Bahasa Melayu', // Pisyek
		'bs' => 'Bosanski', // Emir Kurtovic
		'ca' => 'Català', // Joan Llosas
		'cs' => 'Čeština', // Jakub Vrána - https://www.vrana.cz
		'da' => 'Dansk', // Jarne W. Beutnagel - jarne@beutnagel.dk
		'de' => 'Deutsch', // Klemens Häckel - http://clickdimension.wordpress.com
		'et' => 'Eesti', // Priit Kallas
		'es' => 'Español', // Klemens Häckel - http://clickdimension.wordpress.com
		'fr' => 'Français', // Francis Gagné, Aurélien Royer
		'gl' => 'Galego', // Eduardo Penabad Ramos
		'hr' => 'Hrvatski', // Nikola Paradžik
		'it' => 'Italiano', // Alessandro Fiorotto, Paolo Asperti
		'lv' => 'Latviešu', // Kristaps Lediņš - https://krysits.com
		'lt' => 'Lietuvių', // Paulius Leščinskas - http://www.lescinskas.lt
		'ro' => 'Limba Română', // .nick .messing - dot.nick.dot.messing@gmail.com
		'hu' => 'Magyar', // Borsos Szilárd (Borsosfi) - http://www.borsosfi.hu, info@borsosfi.hu
		'nl' => 'Nederlands', // Maarten Balliauw - http://blog.maartenballiauw.be
		'no' => 'Norsk', // Iver Odin Kvello, mupublishing.com
		'uz' => 'Oʻzbekcha', // Junaydullaev Inoyatullokhon - https://av.uz/
		'pl' => 'Polski', // Radosław Kowalewski - http://srsbiz.pl/
		'pt' => 'Português', // André Dias
		'pt-br' => 'Português (Brazil)', // Gian Live - gian@live.com, Davi Alexandre davi@davialexandre.com.br, RobertoPC - http://www.robertopc.com.br
		'sk' => 'Slovenčina', // Ivan Suchy - http://www.ivansuchy.com, Juraj Krivda - http://www.jstudio.cz
		'sl' => 'Slovenski', // Matej Ferlan - www.itdinamik.com, matej.ferlan@itdinamik.com
		'fi' => 'Suomi', // Finnish - Kari Eveli - http://www.lexitec.fi/
		'sv' => 'Svenska', // rasmusolle - https://github.com/rasmusolle
		'vi' => 'Tiếng Việt', // Giang Manh @ manhgd google mail
		'tr' => 'Türkçe', // Bilgehan Korkmaz - turktron.com
		'bg' => 'Български', // Deyan Delchev
		'el' => 'Ελληνικά', // Dimitrios T. Tanis - jtanis@tanisfood.gr
		'ru' => 'Русский', // Maksim Izmaylov; Andre Polykanine - https://github.com/Oire/
		'sr' => 'Српски', // Nikola Radovanović - cobisimo@gmail.com
		'uk' => 'Українська', // Valerii Kryzhov
		'he' => 'עברית', // Binyamin Yawitz - https://stuff-group.com/
		'ar' => 'العربية', // Y.M Amine - Algeria - nbr7@live.fr
		'fa' => 'فارسی', // mojtaba barghbani - Iran - mbarghbani@gmail.com, Nima Amini - http://nimlog.com
		'hi' => 'हिन्दी', // Joshi yogesh
		'bn' => 'বাংলা', // Dipak Kumar - dipak.ndc@gmail.com, Hossain Ahmed Saiman - hossain.ahmed@altscope.com
		'ta' => 'த‌மிழ்', // G. Sampath Kumar, Chennai, India, sampathkumar11@gmail.com
		'th' => 'ภาษาไทย', // Panya Saraphi, elect.tu@gmail.com - http://www.opencart2u.com/
		'ka' => 'ქართული', // Saba Khmaladze skhmaladze@uglt.org
		'ja' => '日本語', // Hitoshi Ozawa - http://sourceforge.jp/projects/oss-ja-jpn/releases/
		'zh' => '简体中文', // Mr. Lodar, vea - urn2.net - vea.urn2@gmail.com
		'zh-tw' => '繁體中文', // http://tzangms.com
		'ko' => '한국어', // dalli - skcha67@gmail.com
	);
}

function switch_lang(): void {
	echo "<form method='post'>\n<div id='lang'>";
	echo "<label>" . lang(30) . ": " . html_select("lang", langs(), LANG, on('change', 'formSubmit')) . "</label>";
	echo " <input type='submit' value='" . lang(31) . "' class='hidden'>\n";
	echo input_token();
	echo "</div>\n</form>\n";
}

if (isset($_POST["lang"]) && verify_token()) { // $error not yet available
	cookie("adminer_lang", $_POST["lang"]);
	$_SESSION["lang"] = $_POST["lang"]; // cookies may be disabled
	redirect(remove_from_uri());
}

$LANG = "en";
if (idx(langs(), $_COOKIE["adminer_lang"])) {
	cookie("adminer_lang", $_COOKIE["adminer_lang"]);
	$LANG = $_COOKIE["adminer_lang"];
} elseif (idx(langs(), $_SESSION["lang"])) {
	$LANG = $_SESSION["lang"];
} else {
	$accept_language = array();
	preg_match_all('~([-a-z]+)(;q=([0-9.]+))?~', str_replace("_", "-", strtolower($_SERVER["HTTP_ACCEPT_LANGUAGE"])), $matches, PREG_SET_ORDER);
	foreach ($matches as $match) {
		$accept_language[$match[1]] = (isset($match[3]) ? $match[3] : 1);
	}
	arsort($accept_language);
	foreach ($accept_language as $key => $q) {
		if (idx(langs(), $key)) {
			$LANG = $key;
			break;
		}
		$key = preg_replace('~-.*~', '', $key);
		if (!isset($accept_language[$key]) && idx(langs(), $key)) {
			$LANG = $key;
			break;
		}
	}
}

define('Adminer\LANG', $LANG);

class Lang {
	/** @var array<literal-string|int, string|list<string>> */ static array $translations; // keyed by the English string, by a number in the compiled version
}

/** Get the translations of a language compressed by compile.php */
function get_compressed(string $lang): string {
	switch ($lang) {
		case "en": return ',X/+JaQAP*4c$NU&s"#4"2`,1J)_/3|?{B-&)/6E}qs8!kAVqn0/HD[GB
+7}RahdLi0D@(h/T(G1`a@]QtW<kG0_tafGK"^|Q,x92<b*mKb^okGhTM?TJ}4#W5ViC>YVOo6IZ&nPaY)(UPa/xpD#Vo+Lw%;mnKPV^|f6r~m>??`&V#MPLl$dgslU!K$uN.EIi/[D`P3m0tB:]
?]an!Hh1L>MHq>nmS:-"yZXccT?HD>-V9a@^+|LD?w`ej)7K4TX}@FI`M7(I5okF#vv)PMMYUU`p-v+I={0MCR(LVJYV<%%
?A.jIk5l0%;YZBO^mro<
N.MU|wr)al*1kh[U^a-O2a>!&07j0i_Jtw~9*:@j+<f$s^_dNJfo~e#oM7}R|FY/IGFsfUnNT1FApT8TOA=-pY0mRz)v-aOO$:.$%JwQrGHA-]d^8"v$gGDJ=Dv3pqkolewrk@iddADP*HnfwvV!l!]94ACsDNQPtxHBc
oP]`n"d?AKq6l(|+v/:.([p?M8CAoH@1CxniKf&I6g6u0]y39GlPu0XWIJ=!PqP
%GG$9C]1C)%f>abFG+
ac$(p&;qtt+a>cU+b*3WT4ozQt@#,yn=:SXO"BL^:]=z8f`QE.y#T,o!>]E&7B(}ei;yXM+f5}N0+HHpCe]$ERWYOH+7y%rfkh/1!f>{]whI9QdhS=KfI|x^W&>T_z0!@mlWh.>&+dG@<~OW[/q5h?J{+Ivu&rPmT2?ov*lWrmt<>g1=D~dnN43xhq^{+R*}4#b!9aizhQ8S4~g^cN7H.UUs#`sCg8pq[Vi*uI.54myJI7yA](Qq%GVAcH?[y#J{#
5
27wv0Fb;:{5nV_<tJFonkU?
P+Bq?bA9%()gZPNkZJyo>_9Sk?Xxn0dgf"9NVaH@60mmINd
vX=-@e9[)HDEb*,0o";.A;F#N`9o[W]fZ(P>b2BB9mXy
T>ah05/UQq2L^$G9!MPNX)
p)AF/l*MsxMEA;cC(o40<C#"_f?K*oO>U!:2+1.vwV2H@u(>X69ka+8}TadzRq=iMIirK>.L5:nKM9H=x;B;C&A(n0k{(y`,o}PS06.HCHbo8_eh2i9XuEK(,?o9@NU{/""vrF?{,-%^$L*N"kHi87uk`Um+bx%3M#e=f:TXd%fCT)EHO>wb?92s:A1uHwp)M#DS#]hnk>C*.XCR
(pON^b*qTIAn^lz&rL6B5Yob0.F$v
*dU0T=xZO:uqNh_yce&37[Kv(hrg=,11dFdb:L&(J6a1C9rVDk]2ISa$%H8J~Q5GbsK^_jc/%%u&H6YXi
=5K2S&nw-LnhbaEPMS`E`-nN,0
#:^xyS@Ky@>"s|S%G;K[jNI}/8QZlTo5T4ShPpZCi;ZRj$&XxE"o@Ea!0K"|(=$SBU;~:E*y"Yq5(=q)P.!v1#+5eH/F0WH>iTsK:5*Uh}gMnSqDi"!8@8w[LG@OR&_pNc(JRK9xR(L}:1.pLr):BSSYXqYfjKeNjFq:SAisw$5C?JP}"^^W$=J]!R]ec0$+:`.8F:#$!F$1t2rZnY$Y>vR-"Z(D0y10R|n_aLb~=0;r?Sv@@h%3U@oz#pFbC
3Ms>Q1J~Y<m6`5FYk^C_>{-zQgrWp!nqVJr9D$t!8BN^HF0&J]nny893f4FCh3+P9QFnDT4^?T[.t|<
rTs~c.j(0Z4oV+J05x`!eFleFJF,AZY~.N.(0P<eZelp/}*Zl"*[O]ivWM>UtnQ!6H&F[AZ9$^p#0WgN6wM7?JWhT6%nHr%Pk}3Gc0Fyo[mG"KBmk2Rly+#@byqhDwrLby@#%brZq9mj^9uKN4&xWKUxaR
,#@a|e;/SnLcXXmQ`lHhRq|L%-I_;5;`VW[k3p)m,44jhAdE6*Fb$0J$ORR)*kt]lLWN&dA0?`+>GbP_=*e0Y[v-w_m@eIEr,4?+8o5tQKqKMSWNW6&=~$1ucNv+;-V2/%^r1F1x|!-CT#qij(6Jrr@C0VRjGK/Fj/RLl1w&$esc-?G:6tz2;%Ox!<u1OTCv<]b
3%GJEmoo^?5f{!S=v#~=Jvi#]c?FAFmD[a
`&ij!_Oqfud/^3IoJCp%+;/"^?O1g$,Qf`(uCaj"5A.VMXFf[GH3pv;`$Ir#emS(_l&L+Y<}
DSQexnJ[l8Bc,^EQf9qLH,R6_IhlQ9:b-<g$&V%rSky2#;GjX,Zs>hNpj%IJcWB-e)W[H
ugRpf?PP3yFJKGhg_TuJ"*/.
1|/-ETol?ccwS<R{6zk7Bkgi0sEYE7M1.x^<^zvxgxr_
|+UPclO#y%}Nw7"hPj[ejD<y;=<Ul?OJdJM@wjt)_fpD&&MARj@:9
[bXkV]vsM2Q$@*xe/K}$L&=b;R}O?8asq-I2~BrR6JkMED[w&t~G(.rWQrbbg;?Bql9c-jLHyTd4E-1<ov^]=)wl9T[rF^X`aD2>w`c)v0Swbg4IB]G43&28~DI^cnNs0E~yUg,e08|>vm{FM.2+<ZZRq2h;vBKX/&6ZbvB!-DBS
V`C_W-h_!q(f/[>s%"H3Y8mfhX=:#ciZ!/a50e#ZNxd"6~u&q@hjj#AgAQR;kPofMradNCCBqxW`DjXV2kqC`T_U#D:%bY_YZEc:$&S?w]5rvvy?tUYduDL(F^L;
H281bAKd=wm"jmn:rpF9`k=@vf|&|C?YWaN/yI),xlr`6U_qt4ybGsft"`?fO7rSPV+2aDA1sNc-SRsr4&16_L|!2W.go(>.6!+i5ixy$sl_.Ej,hi=npU]79GN_778JxxGcoM}7emGu.1%FMC0XSHlUYs#-TfAiy7_l[ZBLLH%s&MWqy-*U?F#upgk>IwGH=`qk#iSR>)zpw$x)ygDGQxlh@W1vd$EfZ8=*$[#wBTIB46bSXjRBaz"]Y"jB)w_;N,`@Y_dIWL,mpg;C.a8hGK7Re82(F%&?.keaQK*v2<=]G8^473%O#H
H+.eLe2@#[JSf!W]s)TptH%);Q!1Qh8w)jr?@Df.9oZG4V5^50YvE{p;[1[L0=_ddYy??p@$oOt"7ub"XDe,]t"sRtBOHT+_T%/[QFS5U?a2Ng6=KEKk!AS*B$sxT`KIv:.E]%]0M473E`Dp(!
xcS(`[z!`M}JWLLLQcYpz>-=aaNZEU(;F.`c`!N3noXo)';
		case "id": return '+Zu;BcsDI+XqDeQ:d(ANAC35kTQ^l2
kvgj@VKzYN
]
W+.O-91!Jw076Azdk0Z$),UOOtDro?ScpripusZ.te$E"m36zej_nl-mqwxKg+dUe=m<@10pwTWoXI>l"d$!A"t@MHF,TLa.,6_ji%:T-4<HbI(-4oDq5!%)p`CU9%b4uNg6]bF;w+p5A6H!,bFA0k#)][l@gX`+N4(nnWA%s[hMs;aISy(O6S56
gUN5Q1S?2hP1rU*(p#e.R::+Y/x2iw9Tph[yX;A}T]C7nFSFWNDTz#;E3bu}#>l5@4P!Bh2(gq"ip&Vwj.$eO=Qi)1(*<K5-!^%V1|"S]43<Z+
^6.$``erfiR#i:_AKy9t77XFKhVf|f"K[>YyjA?(1rcLHC{xjCme-*Eky<weO=rYPU+InHt[Vn_WOWT!Tf*..7UG[`r&Tb2Dv%X"%,)1F[+Wu`D]a].ehsN&Os<6cs?=V`D.omSxfA-EI@2)p%a,`A
"mLYA#l@MLXB2X]#EVW@R>cqJU$0KbuN#Ov7"GV$?_`4-q;mxB*OEs"g@El$f&Y}+YW/c;a"8QCpjwG6PE)FN,moVa/h/MA.>a>zZkHB@g^hv&E8aw//5;Gy&Rh]oE>{ywak+N%*bb1d]956V}IvPKG3M5%1%JY*6D%M$u+!+(BAo
u+-FHm[ka6!n$AhD!45eW[nbpO"Zd7eWB@iaPgmkPi>pDy0BZ;"0NvQct+l/X%TUwGhy=]K-Qh3]-?1~kgwjY/JoEU#_P7d7?^%FCEs9vikQ!oHZ$@!M@b]j>YkCoy;K(<o}fr7)i~x+,F/iJJ:U&*;!,Q<DeXZx)habRx7dctkKlL]VVoIqAb6_l_G1KMwut@=XhCySLA<s/HV}-ji%i`[u1DTE8b[-59Q?xZHsy1:hqr()$aS"9OFN4OT5"uW!uBl
KGv|[9WP&9>_UGu}B?1;4f*"ia&Y5aS%*Ne^J|RJj*O:TMQ6SfTZ`#h&GoEmaGt[naxnAUEu
^M:EAAh-s_ZLGqCCDCU&T3$qLKsxW-<WD4K4aX/[{-:?cUdt]<`nk?ivyP;2%o:l*56PCK0(#GZ#==TuKK=WsMa-ZJj-{b~bBMbd@%7*ih$*5YEdmN+k!kV,tRiu9uwal#Sw>uUFRxTd}6(6Cc1/M19Lnp=nCl*PdIORXO9B[l%^66iFs
C41Y]J6cwt_CHxU,l@$/%Av!PwG-+<)bzie(xyy#j6@yXyAHEx.p9M+wXW%B`3e%>ceVXAH8Rx)h
59.jb0y#/g>[>gZ1KG;#C{].!<^lM0buP?Qo<wlMO@OI=u<wZss6cl[JC
;n>c%QB1oOSeyqcNNY2bUNXw)_oM$P4+Uxbc&<9B(V71Vq
`Imr>$S^;1Za]mQ<Im*jk;F;X^nP};qPG-%5&fa.R[FlN^`X4R---4EP/B?p;k(wGlcT1V!ASM[&y(_I7_W)zo.JyALbC%naY#11~(qP1N%?T%46<p=5nC[q4f}uJ3ifO@]1M/vKKna:~6K)-.`;0KUun(*oL1Ix~_m_MlMCC"1(CsV8cD?!/bsPpAg9b_O[mEUJ(jOg13#N@dRn:,-:N*O*bXTHX4$>rMR@AI027thq/75D}Ge0S^23)`ZlMXXTR0Z7$g@2"dkK//Fd:0Mqyo|Xx%li)xB(jgfIhe[Vh`=&up#Ctn9C9l`j7]$12][>
mW^I`K>So9+{"#J^1W[EDW&).dRV,>kHSAAS9y
}Wo.RjxN
<=ploV)9t4"/Xn8&<A,I8aQ!7"pA+)!iUWY
2wg(d(#Pn`3qM}27`]x(E;6Y6+3]/
"/C>tg#I3]ub#0"TyND7:ae/sIGx#}y?51>4c$YmKN-g""!)ZkGN-_.x)PEs$XS88x7#DA:X@(Fli7Ocle?nbdnm"mwGa/-#xNsef++a`Tv9R;8z@JDL#[<7Xs#
;5G2Uhv31<tSMT(~
0_e2(f[X"D@0[*OOa
#)M4
j([xapx](l4yWzGnheog?1]@*EnIc*y=A,0rQ7%xmHtJB22=+zo@=jwSVwe0ZAq|+4xom&&`n7pwe,dz+NsmAq@mTP)~>stsp~.bjfQ`9~Y=p.VQ1!%w
rD7lA$ZN0+&MT3nX)Ig8$0@U"TSnjl=N=^D^?C^^n=XGzWRHqA!yd*u.`<=Fr;BE|j~({;<xqx"hS#c3!:Hfh&Xa^jAJ|M,gtmi,mS>D!T/77e;ID?uRJ*0R{pMd5d$_]hgXx145!j09bT`j4b1))o&5$k4w4ELegVWCV7J<Rt&*=A9vZc]WST<`YjLME-4ga-*3<XQn:ZqY?6XT52]-5H2LH`rAxgD(M=N7!DokrXI
|6INbFRS%(/$$hWkW=ISYl_eJj_A7NWe}.b;-?eiSwx7,&`mo6LCRf:iK[Q4S6-%Pfs/6X)=1BtO%uS]PUwEF=DG8Q:$+?/[ZE|qJJgw!#7h,ch_100+#mFsSf(P4A8X:yzIDi,t$:=s$G"4>IAxpBL<Ml?YP>Jh10;)Jb:<z^L@UmCbM*yQe]vWQf#c}?%T/R<OMFDu?*UO@
lp;+:oQ=sG--l3`^b&X!o8oO7dLlI(mSy2.g42(qhP;_Lc7Cl:5W(*WKRN"7g&yjN_mw~(W,cjt;h8G8
yIH2v0x=/XU9+)JoZqtX>znaHL>d4lSIuc^7,+sbBCMAqT<*WTtmXWe]Qpr(byP4n^.u[l%%n.374|F&n#%bM_0u>QiAO7[P_[Ya`A1uqr66R6*zE3cNUl?sNN
gXt)9$ise&}+K5;5x[M4H/O)?_QMX%%WYo=bz*!Ka&o<0Qr*Qi^XUGYM~tX';
		case "ms": return ',Zu;C7nWB&)krx(PH`
mLR9Uv.WZ!#}llrR$_<x_&6GFoQR)xyf@4m|gSO{Tge=;yT;dcX}qCde`?^&!|x^V%[|-yAMRuS]kdnfL2,A%!]pu[u7+xx5=I>$X>=GLn.z=K;F[5yc"2cO_1%Xfo=k^uqtkJ@1,Bbx/Ga>r^B*8HI),K-i`JI.Qo+_,CXuRSMT
->tKtZjG%S3f*!O+^EPO~o]yS,c>
uQ1B^;o$S
roWk0H"@#LnSG)Sfuz^!3v4Vi]r4:R;p:g>:u@[)%p6>fmEGNY_+U.7<_1$.ih&lqJU%s*@(rYQWb
)@23n]^1T>omRr[l$#tFR7,OF.6UDeF]x8k/<q"yC<o;H9b=hitbd8W+KN>,n{h~%bL0h1Wu"Zp}b0tx)nM,?&o7f_aWTiYfa/$HTfMsf3I+%f2ubB(E%6`cC1)c!{T_plT1X&dRX@&O]G,Kf`nF6:!C6e&>@jqH=;;%0:(DWauJa32
bq%:QhQNW&oI:>Hyac1AFZvj:sV
+ASXhrdM$IeW`96GAt!sUk9SC_D[<0=/R4MEhN$I:k=JK_OX.U/r>Wqd$c?m
BKM+2eE+bsH&#konM%O8LUpN^5Hmn
h;"p%VZN
Eg]H3<GEG5!(lX:EK;G2kxX&ezl(YcT<W!>N)_x_<!I2xd/pr9:VoWrj(dlBN7U{$w5I!lvOBd<z2]Tj
K_vWZ3BS5TT?[>yd4kb;+A&:1-
J/$a&&iFe@BQ+cJJS@i*]mEK&"wbb@pCxyLJW-B"
y8be<hm"K^ynZ-9vnPU,Ol*a%J"Y]NXJ)1fy2O[Ru`1
[dRb!JBS@Q%)#O~0hAeMDZ-e
xz:MoXX!pd`,`;87bFy*-N%z?JaM+eILy{QHTMub%-r^+si!o-#cNfq,4V)`=P[oQq4g<Qf1bHe6kX#ERtgpWefIt:0{q3!hs:H*d>;H&*S-@NhQjwb9&1Rv=V83-cr,[ytvX,7<x!a{>q&15AeL7ek,*FouLw[yI!wFp7QyP(KGDHb&`N/q;q5OT:ZY<_7pGQ"idQ@D=P
LVnA&$wNWba6f(Vp=+TQuosW8JFSFQ3yG>Tm^(VC;I{(QW1h"fsSlk~<oVbTKg@o%WL.>P`lW6
l>
,mp*-ii;a2+N|+Jq&I7=,b6QTK}[98VHdrG#k!|"PKBxv;FqM_gQ6v<9Vyy3&2jW#b
<&bH%FCEbYCTLNy8tgt~:6W4]g0.kW%j!l/bYg$+,p$5aB"p9#AZ=nW
U[)sKAoAJ3xkCu&UI*R6Cfb.JC>Nki:sg%lHItagjbj+8$(la~xIVJ8|W467W=Y1O6tgKMR(6%tD]O-Y")Ih3GIdw-l;G9
s=9w?Fl"$#)J+=#5?3`*PC3/+W;eO&g/UUR%.U1AaS=tP)!DasLy4$T]c$<=YX]&/Pu+cdTOjt*9)2.s8M
i*P"M;-R*
&wIyo2
LyyJ6M^#FTZ(|a#e$dGH6:$<BTbBYSB<Nqt4R(o^+r/q_*aR{b(CU!q%xX5QnisjL.zjrvSRPi|j_5a8u[N`WMm:hnUyIR|QZmhE,nF?`FpY/s?FP7Df[&M<xSf-D%BVx1}$2Hdbe1rT/SF:H"+aH!u72iHxWKC-C=U!$a3(xR-Q_UH[*On$</mkps[
3_Z#}uRf!DY!8!nRYpVbpomdS0W+rH9gl3]=t$(e?76(26w&kAr!w<J*)nu.(M9d+!HmP2zS9de85=pk9K3R|`DXfN![9E0<|3N.`>rNx`vhj>6KFaN:`[<C8Ch:tduQ50l01-$Iy65SPMhz!2T)3-Ew;xn488b!mAay#=n-u1iVw_~PnHgaJN{HXi"XN5t8m?{
1HK`c+WN
bf3%hz/N(?sy^d@:hjS]56JB@pozc6]>jJiJwY^+5,RGCt=#f)U`TB6i"S<B]lL"-1JJ9<h4,M6{q*%+703K;1R^KzqX=DQ|6~=
3KxxZ,?o;1AnYZ>+&rqF
"*vy$!NFos6EyhqjTAX;OVD>jMb5pw.SHP*]m3wVj(Y:)A:6b47/Q7)wM^G9`x1uHaOryCSn_IP).Zf+YTnIj+RTamrAxQPYE)cojjECYK@*l)<N(5h34ta8R:.g[hv*~ea1P0AKaClkjSvsW,LWnRB%{l*9W>>e};dm(<@oSEA
sXdp_thW[dc"b=+l_b7Z?8|c{J:bJR`2A[+7_n^Q.#?+o;aU[&Z^5@B9Rrxq*`qJxc{Txu@mqb5x-k?it!iYY4?fg%R=e0=SXQv!s%~hp:k1-D)1STb_H(&M="+6$=W7:8!.i47vj8y[-Nn)e@OB#h5i2l%J0:0+Yfbus[Lm(homYfga*;vB)8|8oHk4G=P5N8}w~,TGR$EH.=(+LCjF-2AUVv1b{AOWYvMhkQJBgylN@G[?X_k<r0egXM-&KOEQXp>ey@Xc1U}
Fq,@B
ED^!D)n]c^Z?YA<_Wbk;>9;`HL%BM
gTna$G|mVT
gdJsleq9ym-y/@gwKeAG=PR%`zZ@KSj,v]E"fEKV2OE"q-!pir:q;Os&m!1=5/ON[`TOf?jH2<8~0"r
djR18-[~^eh4PROf^#Y>,|Qiq/a9`eP`n0Pvr;LHkuO~O"xYH~j}&ZyGTWGhRWx)qiSjQW9eE!Y;"s
tH_IaR7-D
>?~>~@![rYJuLumoU,o%=%K<R88y.4Y90KPpW1x#s/#j(O<m<mt1jiUMS3P
3X=?V+YjbuJN=gJa}EyJYM7(i&*_C[Q5Yv.!*a#KM@63RR3k5`Qd,>E867A[-SmuCw*UC/*b[XLv28%h9npf}!!4-"Vwr3dLWFLRL:<"A*:Wqce""';
		case "bs": return '(ZuF;bP.G/$*#foO6C%htAw@zf)a%]05hd^?kCSguRHTMR:<Bg1[,NpR)lGYxBS2/G,j)-U(`cP"hw6euu>D/LkQ.-Z"B]@W0XoI&f]EFF~6b)3w`_/&4JtS3n(5IUzH[l2TMGd6TS*X#Qrm_3,MKB=lLM(Y$J37T<CK8#+o@;!T+Ta^(snfG(
c
k}NL0@QLr;PoG."![EiK[b4n:B4,5G(90|3W1,Rmojw0<S8:B<t366cI2,)
gc9=6k^l:kB9-aJC&CLN%IM8EZ+"p<h.<JPZf3se1g0>`q-oKcd_Y$WAOnC+Vqio"XX}]xujgr4V3FL%ETh_&p#5y/TN"uf#,%
qF|v(a~"emtV$n"-S/p183>egPQMxN)il.OXhr6ywv95yVjo"8P2nEQD4;uTNX3`ZhD="A]45KC@5>&#oEb(+I^3=baL~f}vm3;jtfNuUxyG*_&eVpd1h7,K&
!8a!OyTN;Q[uA+&Jc`7/`D$pPAx2#t^!F).[M+UOn@JaDT{oo#@o.DlI"o:eLwPl@9<wpmZ"+Zfx&q`%l,g4z=;4rVzIkE(#0rg&[TOm!U0FrC{NN_;75C_[0
4F1+t5G>y/sA^k]hn!5y:4yG{As2JNe!.R2PRmx:im~4&70I{#{ipmE*^5iZi7zH*wAvC.a^W%7BHVg$dRLa2OZb8"]qb.8X3QJ;C>,it:xu>;qCzuRF|B>H2#r=BEN<P7@`|d?VY+oV<,7U~]D>3J6J^AWYLTDI;[g8I
+];gyYVQ7]F-XG9)
*VA~O@?vC_"1Q;+?*qld-W()%L*0okpn"Br6;oij(-${pfwA`J1Z-%UKhRs7
:1?Jj[,JaTaTS-zwY[}%P4YG{#R"y&_B
LEL;:{/:?k2BYC5En{eB3yTsNbS"6~r$hQa3Za,Yq}[6x513eYF?fWdVE,EV8:I%A4kmd@9N$*)$uiOKD%VsY@[Q%CLnDYY5f1w7=h@eyKw/06IR2,^x8KP+:Zkbt/g
w-,`8PLndTKdz!u0?!5(g0yGhYuEqa]*Qu)5nW`,3^9-S(QtPdkgfJv4h%O#!<e1j!i`S./&G[t
d{jdD>4oPNS{v_4]Tj"@TK`oWyvdgy<]Rcj>
FkNHLGE&"7JpPX8A=Z)>]$E.}*kd^5U"WSe(LZcJ!kZI"RDD^6##d+=1gJjyF?Mn4-B,9>8623S02mDR!F82]*P$u0|)J?]d(hm=$?"Z3*l][w?V4-HLEqGoEMPR9q]oxJuBqmTnCxWL1r3N]yz#:BfOS&+awwAKxA0U!81v3Q"+J"NX3K}@AK=26MWaJj+R{Ij%(S12w@19hoE0#N`Pp3uPpKm2}`din9h<)rPy958YK`&:2-woW*QC2JM<nw=xUwa.rA:4*XAf#"*(:2s0V#D-._:V}1ad>
k>yNdPmYZJW6D%r&Y?!J{RDO9dhtklJ&5G2o{i<GUc-0MtI@8Mi<yrAA^s*_DEE"E-z.s-U;N[)uCS;fBfJAy7j]u,R^Y_|>rKmo-a/+x62s^!QF9PmaO:W36j+%O,}&/B%L:s;l<?JvfFe*4,Qs5X-?AYD-H$PNiP|[A39u>.tTp%4!f$S6!#wY*$!.>H8GQ9ChCFYT{vr")*nx7rDaMicA1J71$GB-X6Vh8kjT/N~[QEV%gXRCVieP9j"1QRz3L"c
`)Ue_$|<HP8w"UWCFV&"b4[OrjJ"F$)#LsUsER{!c4G@#r@9qJ982H~@L+`:1nQ=%a+eaX7)[9BnJF%qHHU<?BF$_:I9lFuZxhsbyz%8,;)p4Pu$no-y(/,I{vt:^O17iHR?4aDrSYO*e>@)6thTpj+"T54kq"/?%QMZvgClAAfM._&N0AQ
?(x6=c+h~*ThV2|/7$nt~dTau=K8ZSFG@9J6<dxoTKEG0Cy,pan8E.=a(L8r$97DJwWm;^CZ?!`wz7v3]nel$Td?C`{&.4,05v6i~X7ZyPMOe7=@61sA8)t#(Z/,."U.G*olLwmKr(o1%.39;v;PAD0Zz#P1}aM5>VWSxHsW/cT)+YrIR^4%>?ah]#S-b,47!RWg3Rx."ukNv5*5{-kK5o~?m?H:sz(Nf@"3J[^H|Gb0s*6#$DR`w:yAp-Y-0U+`L/9P|/Wiab,NYHTH$0._VIGtJ-K>KJ:Eia`sYd|?[?*1
3a:+9{gqV$rI>*oOq
Y6A;3ztpkJuf&x
f*9<7&AwKxM!gb-n>"9,ROt%/xp4?):>)HLQutB:@c/4
;v6AK;-Srxu_XQ4UeYv=btw>D`lEA&HdQyo#=Ry1WfR%O&;t)Z&a)Sj3e%/`o3n$[mW#b8c]:fn(fEdex9IJ$I)kE?ZI[Vl6T8kNb*>z$?xsS*3B.^J"jv90C"Gtb6aJq5uPAo#[r`]6uMRsK!$CZ=opx0O?>O?d6/Or[$y93.(YXgT<7D#;9JFMtB8TGh$);(15o-#"2,2XM(7~4%B%*="PV2I9`4TfCsyg-tmp!Kp1ma]j.#kq:llt7%29#%<]^DC6oSR!tb1ra[%CS2f&"[!SOzr@
Zk9tt8Rqn>w+4PUEOyUR97N
3.rkPGnwl+D?meYcSuJ5+8I:Jm{E>4WD@]0Jum8nzxyqdS-<C5tKv6@ZGj-*efE=C83j
h#C7-z:O)L.V0/S_xp"f6t1g.2_R^gU>as:#;3ik3I%UwSo<;[*#^pI"A-
C">koF|rwIce5<^vEqaX
@U0Z>F0[NF3Hl<sD:0k3f8Ny(wcPa#J@9EMJka-jdS<edmieAfDH^J3T*Go~hGIM:Jf#bC":`S5s1<.Dtl
[WBk
r_O20^hi/_V,fzMYB*X&s%r]$[
bYSnsPP:m,fOFF2+z6;B-61UKL[Y?/ZL>P(C_8*iM(H("rsuV?0TJu|0`nyDO3rmw<~r"0RVi3lr&s"RYG7>YJcPEu?Iwqtdy;^wm9+g?tC*uW&hZiOx=Ei8;-mlH5}*c7E>amX?FF!/jaK^JO~auXDn3L4N5^GLeby7XtyI1)uwdJqv@0yn
kBwTKtL#t9Mi@&HcgmSx`$Va$bNgvN&16U)zH,BE>IhLs(hFqA]s)cEAg|)Ygn9E@*g(h)k*LJi[9$4_-N9/Sj[VIe#_*8U_t4#I#A2KvFxJp?pE8}!
h^0+3>%d.us4f5Xu:c4[x@dnXgRv"!iM1K5|@vl-^d2pk-YX1e9-dqDwNX*F`qZb*~8U3InLC=1<1CpkQSc+8pZ,-#yUGrs`aVy.PqLXZL9w"rrDBbXQfw?63n%BZ6D$g$gqSZm"Cu%xBB98+K(yV<uFr6Ig$lQ2^Ndj`rc"d{OfY%""';
		case "ca": return '*]^Kk5IAP?T@+[}"}r#b3"{E-11tg-s^ilP*T+8h~]W*[FcHZ@bZ1WpwaxK*)#E)o%kHYBVST3ht<QtUVU3T0nq+)XQf=_vs
M/I5h7Wk^Mb]*y+IvJi4c-!@Qr!4^&tXK4&Cwmi8t3NKD0hBMZybt~EK;mJ{Q#j`D#=/hg!$K/l)j4_Pl9$:lZ^iI>QlwyH%@g%WctpclH5i(I+d>,F[Wpxa>EvrnZ"UO)1IutFM1we2gQST?$apnd2eLv0hMFR0EV9?B}"wh~1{5=i.7m$1R7]zKL+5@N=koFX.gJPKbZACLU&T
Ts5p!#8m(io0bM!c@M!F<[`$bn^<,PI>0e7U#f9-4am)WSd)Z(/rxqYUQXwpb5+4,LzG0#4T->djhqgInQ&wj]l!Ws:obXVXVbio7?9D_1Vg2yu?d.6W^H=_,<sbyEPxXKR`IXB/{cX?MHb?:F|nJ-JLGF"4|+J:T6A!JFS_S;[]0=y!S-^%g<%o]WQS:/0*xnncWZG0lS5[L>$X:Q<YkeoXg(2v&fn7&X8&&^``{*XhXR(o9bF&N[s(w*6O31ZVix5i37tj9Pqc[K$<Rn,Z]E"`jDzn^0_T=u/,isC=a5t;Lq:B8S?7N>m@|y!:H1<=d
-&T^y[;<4R>!(kj^!0|KyU^ywspp_OvX/K]65#/awZ9vY`r8mGQV"]}Wj[z
@)n7~`S>Dhwd@sQtycO?T#l>Vik*li+]FS:;kgr=T/rNJJijvgsvtf5p|Kj(Q>4Y,M:aOGs)hb1n)av:"ZxO5FB(#NY#L,`$w[<Zt.vW/&dRc6^#fU_Lh/1HTd.^-aO)"f?rZFa;0RC&/d@i[XX;za24,;~432n!
iKXrkkrR73bCK]8@$M-]f51pEeMP`DaMq<9REKf#jX7s,2p[:lL/Hy(=hd?GW$.Q0r9;#6%%aTLQP!(//N`U
R3l&dZMYO?L*c%U&8P}]MF-O;%7+g=Nw&QW)83>mv/bF=33,Owc3A-,6*9?q-QUkhE}<_g"wh8$KEjxe]OWf;?(cbp^-v`HQ<Va
A.a&vd`y>VTD.:}1Qg.I@-3-}7$h2OVt%S{X)il-i<e5r93P}Z~(9A;9,"a6T,M"r+0qt00/-]CD,Y~!8u3;t`pZ.ex0]T1kAvwae<=a+gZ5=ll#3Z20Y)-!1sc!}1Ns?qGYj0?X@.>eS9k(UD+$Oos$kXYH2CyoqW)2uIuKdq7TUwQ!Um@u<AO@NF0>tl}w1PPRBk!6M9ol8M7z$7elRZ3d!Cu:O(T16ns2p/Qo,Q<M%D`3YE~$":TSU
W(0$(tJ1@S25o
N8m17$<XC`$<W`A.$0<naK|1N]r5Ics8Nd<F6jR`3OZVG

uxmFeSnEQpz(<%yLP>7<EEHkmH9Xgf
),7M3DG@qa|j4sH^"YlhclCygM1/Dn
n?-n`Dy5jveVXHo_6*FT8vZV%d-*k7BdbxqUpHrvO105`";TfmoyfwT8KMmzvx9n$1l80WMdvLq<4
i{c+k}SoSdjsHBc5+xSXfn(SKIehv&M-66&YoA@o!s.zIE8Af(v8[+9X]YX`69PmkFSSEuhG(YRx7INMQVPO5oeO@,3mWrVw^g,5k`w_&xwomMwVhD%5&D`N6j=WY!6kse:8<OviD.!=]!9$r3YyOVnur%4#D>Ks(tLlGy$Adc/_".*V3m:*r77eCuFIw@lH:tG<MY]fCj+s&Yk@u:18SX]~W~6x/IV]cM&3XLUOs_Gvo{<VXhwWS.:/Z^daJ"WsC8B$WIT
3[2N.Vh>;.-v#S%)FRTpP;-<]H%y/B9.l=H,
:_!!l"4e>0.EY$=u;IVp!C75V)<Eu@jOZ,g"IV`nc_9j@B67MOGGu4V>iNeLc$-tTdtXhy?/p3qUk@F#b`YOk[vGrI8A08m<oUs;Vb!N~;O.xw:2<pS;|[&SLrVfp<T4rDmNy^*Dl40GGnUqt#i[cf~BWX`$rDf
?2fS<,$xdN;mlBE(}xf[uC@gE&_`qG)P5#W0c2A1J/5.0ijDJ,0*A
z?-0G1rW,wV9!E]^#L/b{%uqJYo+Uk%b<P>A>-kRsaL5^Y-GuDp-KkRj1P294FkA"=9]P>vc{OOdqBVAyab46j/j}H$Po5fVM#I:fPxFg6fVGroxfT`lD9>+`+/!=2=y-$>PCWrrnBG_j)1CkKMb-n2xOJ)b[BOyKN/.-&e0(&uos!%o%h}^.4F;U1)FyW3m"sLb[h3vgK6Xol8Dy*R:0,@M/-/WoWOG0nPi@b7mq3:YwGb>fF2ga3/<E>r2HW;fq(JR/X|ja
ZeEXLh:rit2n>tS?3[D8jpava/kXF+wB>ORB4"cOIQ!Mg)"R|vsa$BQ;=H`-[&PIb1<F%Dj
@S.=H3^hR>:E%KySMk|b-hUuIRP<A!.lMRr4m1Xd@::YK_rcZ,NwPM9r/i%:y;uT@orh%E;gp(
U:xB4ywpO(B)@!k$m<[F@0.Tmhr&@.JefNt;7SWW,-:|IGq8n^A@:POy>%&juN;""I04)+H9B?cZb-coM(^|%~1ka#;gvIhr<jLFdx70Yy_8N:qm)/Ij17lu,Ny2xBAvMMD.@
W^s*x{;1[9F8%`?B#Yq,pJG&!sBDU.A(aK86J69m1-`DWnoq_Tw(n~DB(UHkKg*FRb*s!~vmgufSU.`ni.sFF,=EUGaE;V$v[/Aa)Z:h>>&zbok<#1QupE6GG6x`/%mI>K^t&F
-gtD>-&;OW.7wK^!OaL5m_SPtgY*We$0<Osu(eX/^7v_W?2OZ,b
(h$$tTtJs<ijItw.R3yit>Y6%xNSoqLc|geu.<8r-d^f3L8iJe}*1Fhumk3#bRo@3A?2$g6GiHsn{jq$1X0`93,X}kP_%qPJ)5CsON&==GT&3[[A#:CKIj*D|JRE2i}/Us
-0WodY!zoQ&vtQ:`?s>$F?<M2](hGEP*./9sXVJtFw9g1@JlQ_8Jgl6_EL4M8t)j*DJw@
0=qHfZ?tVv5WI4u<K_pc_Y0h>2kz#{4jnFdQ`H>C[P;X$(N(0ThJl7QvQr[r"wG(%=Hy(u
:0:vFD|N:L$EbRDmM9`xud3uN%gaN
Cm:3}!WRF3^,lg|Ct`xi{5r/N9q4V@eDld}JLg;$IC)nS-_<n3=knG09h+nW,Vb]CK7o!H$3!iJz)RUL,o6r69ES,Yj#m3G:S&1;V8D<
pY>vX*/A[#]VEZD4gJal:@fwk>;$&0Hajp>R(]QWb}5;';
		case "cs": return '"]^@)bTG2*U!(ie"]Vx!QJ7*QE8#v98o;2Ud?0`(
kj/`GoR.lLWq7mD]Kz=Sd`qw%Qe8"GG@dJyiIt=N.`_bJz&hV1klb=h^;`w[XbCyq9
S(.jd*1c,0H+Zq:Qf[Vv1=HWe7Dabc>S#vJ*%m_-iy!-rFgUSBrS4`7^98c?Z^2H,A^"e`fGUh#IIB,&`*g
/!)*l
l_Qn{B[n7waWF7N%5bGYNBNw*K50!r4VP0o?o>(fmw<^Fq>`]HdN(,QwG:5n-h[=F*3+W;hyA!?ixdDL6/ZT7C@mcM8Pzmp!&
8eUmPrnN8`0Y2,uJ%[$OHO]sHep`RN:f,+=acKFfI>xtt!#3WJ)ffmi#3:PK3&RwWsnY"694$K<*>DWVi%YhjCtcbX[nH*@h&SeB-Ufy
mIbE5q34rw.no|s!x)S$GmLl[wp_=Q1k%4ps+^iF
b=o<e-sD~V@7NjFM=nH][ntw<Olr*v9^[XrNP[1#tHt3@dmM_mgw4d/]!uFCwM#]xcoGZV*1zX@$E^spX3y5Y,f*yy<@_`B<,?=xp"G<)O/x7#_@;v8GvL*oOns3mv54<R*uuh1x>9UTVpc+KK~MFRj-"sAs>+wm>BfOxO~Fl,ikmBP_Rb/WixGR._#3~DV/f=/m@6_Bayio^6]Y,$p:{Te"+9?Ij_]PQ2tPFskmB0Uhe<mjOcl]:^oy9%aUdCZCEXiGPY):J(3[I*kh@$.L$ilAZ9@mEXc>Lob:Xe:2E*Gw;wQZ@<rs2LsDlUE)skVgw&QfuD="srXY@5:>."VF.ej3LS7UL<4`nr/EDM4p>Ay*at[xF;HIjKQ?.+zHD?)_:7Bby8[@U*dIHGA8*ReDTm%T5!;O$Z&01JN;p;f.cMm@8srT7f>y,QchYg};h-qu%)blFcbbqsyv<)|L5SB?VOD#OS"K8*:^![jv3yGS9@sTptdf_1{1p%KO@H6j.^ad_+v80Ogy9KZynrgMcCwvNx{@y51#?*N9?R&T5?gA>kWS8&94g"FkvN|*ht!K!ku/Zwc+g.$,=-II~r(iid[Z@rly>>3ESOj2J%Gh1&EwvWXOPl[22:;V#NQL"-38|X!Pzg)fnECN.H9c1+,*+l.fm#})(bNvz)N(>)mPdxve%XxF:?Gl?F&ZQLst}1D(-$9&%^QLbds#9P,3}3vcwN[h]t}
JM@D"jlyN6<0),-B.jiY:)2$Zm%b+Nqu$XgL#fe9oolxw#{8&4bhcBCSK83kT]o%9>ZF3j_=rt1=Cw#h^kRoOF&#|D.P;_>msFO26K8L5%pjLp[Z55.r@xRV;=2K=he1=_o,-lON9ayTbn+*$x#+B"rrrWg-:nYK/L{3jX{sC&Z#7I7GmL-@V;Gp-WO0@4}0O[1hP+[?:Pfx5(BLgCRL$^~KmV5$x
qR1Y&u:a)F9!
9k<ZA+2Ra?[yn^R]nufpct_}y}GQsb]FA;^(dl1n$aQaF|dT"R[-%(xeW~.j([LQT[xzt)T^-V/?in*F!6_cs`D[eBc6eq<5heTOTA5#N;J:"Ldf%?P/R4jX%$.aS75:-Y`j_H??l1nF*?J,^BDP*zRu%oVqbU.d.}#GUHk.Y>Ses:9:YPfWwWg8U!Un_dfr]34Q2v@DHoVncF/eLq
a<7dDZV%$Q3BQ1#m[&}8K_AUCT0Q.>q3O,}Cg^Vr71^pul47>Y!ZA
Fpc`wR3j,x"r6A8eW5^JOG5G"*_OQxM6n<S:a;HsQ8SjgP^dN)7m"&Qt;Wc)"G*Bi-M#gY6
2#Jo)aaj`5QmAU;":k:-yeWqzb"r"lVFwREHz$krREFop%""6!VI`^S&ks"ois|Dln^:*DIGa^aq~,svxISt^`yuEESxPbRqMja,gJo9i;*-CDNG&^yWm_f$$L=awY!,GdFlie^g}G[eMwRQr%#2}qg
03In}N4462g8Dxn[it&TT-w.62Yj0ZsE
>U4*K=3.cWm([
S]9_!)t02KZUUf-&>-B=0"
RNW5GrmaHOB"$SFt_.,!JjTF0hx?.qYRaDIe(#z;GuNj@K%u=p4N~3Q5VLf<;Te><u|Nx9c#(Iv%.*]I@0#vCcJb:h5Q?x4xC:%Z
`6iC"68#8!NI6-;X;N&|-`i+[["i3L]s&`BWl:%oYTb<(J#NDl%`O)`wkKgVu{@yk8&79zxa#5>O0_@mdY]mE"X)&}A}<Q:g(&9R"#os<"V"dukEbKW@N^lFkcdwvz-X_>_-fYEyM#Cl$$UH
rfp=XC2N<%T"4hpL$KfOm^*!(%5!3Pqei2Y)2T?226hIrIs54:})BxJM&ubd+cWY,9HxZ)3F[U[rPKB_IC0$jc>Fd;PJ&:5K=?
)9kP#ub62oG:<[yf^KX/J{srV8y1m}:OXR!LK.L0i-])iZ(CJr2AL;xA>$Kj`fK%BuN-G+-U1+fd+i1Uroug;MUatMJk9Mw{V*x-BW0=7}#4GT.:I1O<Q>a+O(O8?OE[P,[J/_tf[*V?8"T^30>VKk[NjvxWt$08Gi[*A[Dz:?hO@Cu__,I!U?NAM}VhGvH&Zt3?8Ti?-`qvWkJJD;u5mOFDINe1G!wNB&n7$Eo^XMkuK|pbJ7(7bCo}[-&~$58NBksHljwN`$LF_7giiIgU](sKp7H!"Un(![w$s`8tW[;1_i4G#e/9?,pJV,40fMA3iqE,O0:^L]KN>;UXXv:n3[Zz);mEQhch==:80djGbRHUoMd,2skh$;>[:n6We8ym%BUrX6+<+;]~,D!a(-(Sy_E<20@UTGMt%.UST4T;)YUe=CD<2|9$$?)d$6>!p~7XEps<)k1sCD>[Kn&q=IK8VkEe903/(}-SqK#!%WUpD"#-oQAWT$BoBP5^1X-QaJ8E<|UCa
_Ee{.I-]H_P,(oC-ozZg7%8!`:!y8wjzj-/JPFm7.4N0%p^m9G^<)+)iey^yVF;;1t2jo?H(/_S+yip3UT"+W;KG5hmPP|d~@ov"6}#bx!b@
{O^X*Hq7%tuOmUY:$uhjDKF2.!lbC>f6@;6G88~-@?8&qjz1sW3X04Yg?<y5@kpdo7:6&t?78&Fifme>0,s`RfGOAx)4>HkM$2/E;rBZIhBP
tl1MXM.p4):{wAxB?Bc^),CzTrPD*G_.Izr&#IV8!7/k8mFXK_</L

&v-`s>M.xg7x(Uhe^-<5=HNKX*2.|[DxXXRYWkQgxixqg$<N5"
[puVOP6k/4ZmfDg#/?gs[Eka;hQ]7$R#L%O`c>]n"C]Z)uEegjVO.alC
b[P7m?g#+TDPVaqj%uR2FE:yJl/1o;%]or[@9&a+;"6Lt#3:QA-<VJ1R=Zl:Zn`_{+&m@0b9qn8W$Gl$9Tm:=<F2{Ov
.,`"H[2.RKB+
Pk*]mWsBl$7EVb"hSpYo
GpLYR+,fIqY-_?-y.6WR:?R=na{q+v5`d]Ft(tpk0.
r,fU7yb8qSQyc7bnr,2(Hy,bW[8vBywH';
		case "da": return '%Zu@ibPD)/$4oh>#WX,qqfs@
U`Q;O21mN1tD6J*t0AP8I7tZm/^%hGQ8&Yb<_ry@Bt<~
e!Jg4pc$(j0bSL7K7WfAmBcQ,De,G8!/f
+co=e^,^,JN4TX/>He!KGv[O#^RisJo:EqEt$1+!UaFB
D5c&yJ6[,)M5l@*h_FSa4_2Yo_&#2S$ESh"#NE/_87#F",.%?$z)yQyZs=%:_5Lm]%Cs*1<Ex74Up7"Bh$6=5ufY?Qb6d<rlO2WnuAFj/W`?`(oHLaEZ9]3u+zO)qn::)WSNGIi[8S=NC
k:*:,4Id?6P[m-1oNyL!H%(-Q9O>B{cRsXBIImD,Z"2MTsyRD=mIC=)|C{^L,n
!]^kbkTs2S-Ab[
$/@msGA-
$GT%t#9s:AXfhQ"@7$4mdc=TIw0G8"Nb&t(vD$SY5=wF~=#_o8Yg4bMa2!d!X/I3TirT5`*0JB89LK
NB[zsUFW"jxwdy9$-)TXNqwT<*+hj2KR3P=&r?Wz;BZ])W4;Xm3qlLR2=wYNWPe2:5ZQC6Qh^J)+>ac>O3@4ha/f%4ZLBP<0/S0jNJJQH|d}e>[f--SO&
P@98*WAzn?^N)j[6%0Z&1>&~@".,T3PhWqE@66te2bWii.,yGmNURITbIqa"Lvv)
GH2Uw[pO:kn#vltA*(wC5duw4a)$6Y`N,,L))FMQbaj`SXxB7?fsredy@p|oSYcS,Jre0HbX/.bT~U|;vN==7o;PT&KvGP
k79aJBaQ$Ki6,)U~Xm`]f@e@7%1qtN*8*PO!"@C}kx!w5PwQN"*ABeC,-]u>5Z"k<4:@]0+b2pmNWp?@W`50e*y``vEKkPr..Jyg#q+Zi4Z7Li#L9Bt<W&&fuq+jlG274[R0Z4/)!Cz$=b-9?efS=rvvhI[$8+"2frV#!bOmSmddO7qoN~)U(M7-8nbr9J-m2b@+:`9{W"ChV6Xp8@(5/a:nS?7x+5#KoSp!Z
lksVn_Entt%99L`vDqaJ?hUnb*+N^}&o2_Q~xQHI6O6!%eZ6rr;qoL0#SY-8mB=dI7(4D3(cN(*!l[]<V/rUtz]Di~XkPzMR!+49WG,~iw_U6}KZ10Y`wIAf5,bA:<@AZQy1bAMJ/fM1/P%i2Z!7SuyTc0HyT<i~;0+RfZ`RB._1"+@+a=5A3G$>tNR*y9^1SEqtt5#If2d*b_3)^-uVb`B+)][x7y+-S+p2G;GPl>qYo(,yMNaiEk_/Ysqx9o.*=)8yH~($S70A1k5@+N6Lp
/
>]I}nw/;)@[Oj
"5#j[3H#mC.9HfJ>D`]*,E:`h=`$RE5Q]2o~T(qSQ8k]qZ9rGdIj6%]%3XwDvfBsCS]+&N8+"{&>gEbI;U7Ega*7-%4tS_X&T!lKMYc~,Ac+92W9LXg&Oo<;I.9@JXhkU3QOJt2z$VHiw0)&RV-0Qu=Kx`7a:4n_DT%4mNI+I1s2B-JUW~trf9c($8/J3ofyXt%8um7+-o.Kimfb&=MD(`9IB/k;ORizVKJZ%$7}HelT6VNcE.<=1%:Wov[P9n2hhTlI=6qH&bN}3y]X/MYoV"Pt$4ZA(FR9C!]G,z-~Xk(,f|.yDE>BT{HXhxI9(ME.[rrap4HT1tU+1Ufbwekh.ZQHT27YR{G1&+g5_<XSkhTu?-FcRRr"iZZ
xY`p)}u[0x3Vx&J8N.[5p.Cq[M4J$7hW${gh>bA-t[WTbCA06k87Nz-D1?h,uSC/Qa8?yI*=xA7![x+w?SB0N|>oc?*Q_b<y32:CGi2>N!d"!LlHD~Uj3e.4%?I*6rr9*$MvnBq,_P]r2/oG&:68s.Dpf4g*&A]W4,-5(#7Cnd:=RIk.Kt2{sc5u
DM+iH(&b*8iI,u)M7ES$Dix:ESv8P1ZiUAR=ZfJGMlZ%Q7+;WOSeD)
!oMGPfW$7*@8,R,wh`vpq~8N?J[1ev
AM+04Eu.|T7-W8M`K=>@]0$ks-l2(%{3YJ7_d*6BCl>"KB
8NfjW[asSjyquud7u&xD[xl:9/9AH]/2TAY)p_SQ-1;
)ixaVAyaeN(RMF?>h{484Mt==`+mR
D9&<!|<EKR?0=uMl*!Kj#ctQ6`$[;!J._/$f(U5S7O(2uyd4sZqg99(nZP%*D"B%(A*[-hI~"u_
H@?yFc#Tk
["##6]Q#(L@@PPw=P1F8`?i|*7To13
4m#Il=1f,B&wEZ)&R]ANs65>WPblWO{;X`L@F8h]@^|stC]Wx7L"<HFrkxbU%[bwk4$
qGJNDiz`K*&3W(13Q[:2V9vs]YrM0it#z(9;B6k`=7!Kf??9bQl$yN.BU!"!r`Mf!;71o9m&Ds"NRoqe
_(fnPhpSBK9n[sTJnTZucO8oYcXTpz(MQ<2NM11NL}W3*Ww.Rz5en{QK-!>LNh7PMf=d##A(BoVV<-8yReZp9TP(`-U
Wc"{*e`&AVws*KZIE13gj@69G.*_GbsfOw"l0}.Np|pE+?,"Ys
/`>]9[!)-#:5j1_x"(Cjh=z<"`)DD5j?RbS!j[EBwY@*&R(A,-l<dC:q87IPXcZFm`f,!dABIf.i?:-EFAhth%CCBT0Q__;$tez2.)zHd

5Zp
[DT}>lsGMb2*Iw?PeKN@5F(.0xFau$$=AsG3C:qRv/.(eA<A0_1!0x!6P|*>y]9acpHcFz.K5K8eJqhBYn:9bGM]"g>I-GndDwo3-Avu1y"o/CSq>)PCO!;hH;Uy@EJY2=HBe5MAvXL
v[7*bU1QoN.OVdaxOu0VcKhf5)Fm2a&
1u[fI~?7o#_0P_43fJ073{%`P_L}iYSIRaSajw_$9g2,yDjhSR]HQP
#hccvIak(?y++q&DKmKr-A]$P';
		case "de": return '.]^@iaPp=?SXcj"71"ECe.XDzdLYI7eT^:@1_4h2!3N.a<dA#7uU,B.xg2ju#nq`OjOo((#g87^A4hn6l"nO^k{v[Ef5YeILmspAZ=hlrqITi%&N!wj*^R!Y#[gYg@v
Ua!W@&)D#GF3mB}06yO5>-f_nEtnsvcI
ox*ty0&h]"P]g}j6=Q*qP+1a*1Cc8BZN/%P5MP`w>X++hj3/gU+R>94v]vfj0hSROOx!.O@PYz-ks^1"tsK<xbQ6J{PR_kFW"b:4[lOv%fi;j,`n`2gmg*D)7&Hymu)q5Yi:cqdit!#o(W=*e1N$tLlC!++3VA#e4
-q3#Q{O)g33^Hap<ZFmJqO)R1pb]1bR((d6!A{ng%$o<Vmr@IViWF=W
O68,(J/&M$b@nTykf#n8:4+4-VVLfChiRqxtJ|KYTpkw+ceJn3tvY$)u83opAV8j*uL~)M8&>PXVt5<TcJx*KSB@EKu1U3CdmWbB?dQOP<,&W<muhR1%k/ne*SV-rU[>h8R0^/&kxiDMF"lvcSrH(1aYuDiq`*V{U)Ma`J.wtfF7NmKG5<KTEaIMq
HpB;6U^}EzJ,ch(m],&-m*(5(!=C8:_,2|B4V6?zPmk_!ioYGr%RbG<rN}rKqwK@rHrZNYnDdnH6M,CiiG[#V5k"U:ed]5OhTwe(cF8s21&{mYD6`OW^f=bc2AN+dyj9>PC
78H">e]am]Wvr`R/jo,BQX5tGO.-@u(`O8*Jj0A0EcH62X**w,mV>~2GTc5A$e/~$B$rFNU/SIfvqd2vB,5X3o4=&UI+FINcHr/Y3K`5
L*uOMr<x/VFE")Vny5uvp`t
|1sNGLbF/!tXK"uT&1h5m8c8C"0?$Q/9y=-9H:Fi1.HnIc-3/6|Eh
yA18ObHaritx&ouRO

wk3e#}INWMa%$?]R&"_F
zFioR$+9B+fem:o+O"W2/G4L58_)w=Y^uN1,>?YMRFs9&k~2+b{Ts)-Y"9)e[j$W#u42+Taw:]PAr$nDB6.[iUa5u9bA-n*[R!VVg2H`-0K@9ySmneCa~27:?FK7NIbe<sv(+-s=7QVZOB0EDy|Gy0t)n"y6Qb}#&FDo4/&JV/uuB%cp,GPFm0J=laQhGK8q(x}+^J(T%K?M)@iy)VFvdZL-9HAZ6SLrDCY,lo0Wgl2E.TS&(a{F>x#5^CUSYtlsFN7erGw<=NG?LYrDTUk*["
CnVz/NGGC|,5lkQ*e
:U#C
VgX&8p@)`]?C,lh&{V,5MVvj>c<8{AoAWi<J&KdtWgP1
;+]
@dyKY|;10Hg$qh^U5
nY6Qz)e$IggRXUt#L+PtcZV{N{)_uf_@V"^k1k3lx(!YkyQv(70wg8pEj&E
QRO._&,81<n9+q2gXdB#_@J?ME5GLj$
eFEjxzk58SZV*+5BG%ei@yDFc|l#bp?/BIah+Nsk!Db,9gv1by2k8@4d?UpG.-F(&^CkYRgD4EjVh6VwU.V-HsX4_M`*^a-zji-iTx$Bl^MuZrhX"+lo"6!Z%Lc>>?UhdS8LTirW>
XNbzP>4vp0Y2uPQP5^-sP$,_9f1e/3)d!h){^<J(=mr?T3di=:d_Xj]zr&%axkpa<1k>AH(~*^;QYI+:V<%M.Gf7_n@O@[4<.E*Mk{3YenWon/GQF@h%;{tWF^8tH}&Bt~DJ`3sm?$KHJAp$3>fxByNpVUA>o+jE2`#q@luB"Evitpw+NrITHDnD(<eThFri=Z>@[O/Jcrqqo.W@e(?SS>,WO]aH>2[do?sPJ5W<lN_-3W2n
s,i_D1K=&dn#e;qOVZdGnpDbvE7l)Wku71Ji8<?e0wla9_7K8G#x6.-e7WQ;>vg"WyWFS<EQe`Y<i/"2U-dtoX!AP1KUk;)
];"sj.$#LeyN^]z!/O>q9+N6vDprAwQ]:E[X(/uIvIgC&=ma)j7v.d<g-g3d{B72B.e*{cyG6ddoskh+&7sJ*:)XBhAF4!aAyMmyS*]9BH:%5;3"Q4
dI%T^/1gOI^n^|r[@5Oyx|b!)"e6CNy"#P4i%0*CwtS@&d1$<%Bvl@B
T[N@862Pks9RV>pF;@)d+fw.
:KA[8b32:Y|C=U2b=s1WU#(3&ZX7Psw%qiG_olzKU:z8sYp1s`7B<.wNNeT4SFY.61!1"#okL8E"}e7C}=qt!#quw%iTa)}^^6N260
Yv^:kl<B?0ed:$>&9>`r9"
v42K`4=Hjj4uoOHHAG1CM]oTMLHIw)sA1082FMgnw-N)k<e;q67r.J3Q&)d`454xF4uLU*">6(&gG6WuzHaV+x3=<?G8c.ocnP&;jLI+|hQD[SKe{3[Vfsr
FTF-h-77AF1u{V^^4<4YYI~M>l#em^%C^7|QW=~#gEn8{:PjW]//Ot-tn3;$l;_-}P=0X?re,0hg{<om3V3<_G31|45"1X-fZ6rO!aRx})wvJa".HFSLNJm/(3F&UVsM]V:SQVbN;Szq.f{$`3zH!r~YaXtL0VO42*IPmh[(vRQ2v"^n5uL4Civ17W_p|^o>3f];,jppk0?Q*>s0?sq"_#[`OW/aS=iU9pb/"v<6{J-w*u92o)rV&X4$&:~,^Dk[+EdHv4?BPZtX+xVI%uSC0OlcsygtAr3<hucuwctE""=^|uZ%05gMr6/8>.+f@Y+=60"]];cY5L&FgV2K/88"S4HJz[H).7mulyD7BuAHXp(49"g1Z[:3!6YEI.bg5]]3>[^Plrq6%#)w5ZKFLWo@*Ba-IO[$OFF?&.e[-L_0UgD`z=-D1X5p5
:5sJzS$7.-`+fc1C:6rfkFRDg)gd{#[&O%LQjM(
,6T7@y%
_5U1t,n7tYj4@L88y-AqcxEk-`64HwvQ@H-Us"?wPtaF5"cO6<ne73|9}c[0AEQ.G>%H>/adoP9]zTX&_s.,
/n%b+yr>jD73mQQ:C
CG)ST3:B*4dCs!
)dwa#0XF?HAoX%
uk&RkvW,Qk;@dkaG#`D#o3%(c
DSaScm@.PcKK
tXxJ6
sfB"%t+:U:m^75^OLyHjC:e9mGC*>%_:?NxN8sOZ5`^bG!e<0Gze<9{S~9A"oPO5}6KIwhM6xtrsjH^WbFq7;>2Z+RsC:6nR2vuLLxz<1cICxH|[2qbtTIJg-u_037Ap$lg(BV@S/j[vZl<%y>7MR$M"&p[.~K;?^*ZZg:zbVg%sA-"N7w]
lT+`A-1%<2W+(kjg5v"EPZs>7-K`K(
fL_j>6SU?uQ&Dq[$%Le=86*K/z=L0Fga?/.7.9u}Z|^8fJ^)xdN&';
		case "et": return '.s`;C6KWB:&S>eMN*^f0?bJ8}3B7*-=EM^#2t9{puCf.]c=UXdeV,F|ve;47*56o%T4Q1KP<@/CZ"&3^zrd2Dyvu9LJCXY|sen.MadRO!&&GkPn.KJ(n1b7,
#B"]Q^K[SZ2gl*A{4-[v;!w^%n&?-%nJ/(?714:n]<&cO8:tU8b18Fb,chQFg]^8#wAkN7Cf
gTB0_E"tIfcw@7y"7Pj,x"B!T;ba{Y!QGBm7L0A4B:]n!rIN?+$aQ*d2ris1Sy4>-4Q1Rj]hEA#-WK,H00SF?A2#XI*=q=APm/<)Xe&w(Ac+"1k9VO3ZZfGYuKmAE0cjZm:/NOnykL_^!n1
@:WtH(DrNO5i<"OFJC10<fKd)PEmB"_oGhd4V_Fo
7!!{e8O~mP@q4VQ0%8)JdBYKaKREl)ktJ(nS!VG"0%>Z*i_JFzLb6@)!,(ntc_clR&9_A*i<Q/T-g,N0sG_cmcdVr2dIC8xFYuZv:XSrxYAQ$hpwZ=]myV1SVl]T^+cYS
VfgsVAbh"$I5bVerN3U|)20zCMEoTBZQ9)RzMfLVd0g]B3I#4gnt=/6)!}/|oN-ZDRD4c`*+Eil`iE@mD0k+c)jy?nH0_[0TDkr(7Cb,B8Hf;6FTRsR%(0Of!tS`+^]}PEU/6q``;Bez4Gme.@Z?M;S_cOladh=?Hl!zB(.u$8ig=TBs0e`W>+8{#_wuE>m&0~>oe!o9q!b:6n:;a^89_Fc+jP
bD.CvS$l]9q%%M8CMm%`V^+w]wM&h9,PQXs4bPV2%&_Sb7>>rRo(tajVO(!gvW<t(4U;qMN)L@sd%p)x-9T93Zsa=&!bxIop0UIloW&rCcu.*4fyUEKo+JySO][MGO5MTyOIi3Twcj./qK;TcE1e0c~VUn~h%_%JT:&B@a(t")h>qpk"B72"ea:/RRsl&f^kA5a"#R{l?&u7uM#_N$MPC81-d0)-$"bJFM4g3FZCz9N^M>|_R)K#%X~Z
.v@C@K.-.@6C@}(+XTlzp"m[%:]?EcR?k1$XR7o]ox9St=RpX}pLbSel6L<*-(
PZ|^_FL":[M3G@<ceIL(B39D;#9nc_e]D>zjx3]N-8(u+V"_EbE(g]I*naVpbBv?zY,B1fr1W9UawJlcD&N2;B~>#i]W&4<U;pM:cA_N^xW,/XD]/]>EL5(F/r9Dfpbq-+qds>eZc:yi&**/M)zYV-)/9w!5^20h7u-,=u4>=%L!>,J5*g.6,izNra]E2dL,<^W7)&z@lPVb^;8%0v7YP25q2b9l!91FQ
g5`o^;-!TP&6U$/^^53-VR#)Kx_PvJ,l8XKq`I/IfBYs.u!2L9VJ[
,g)o6T%SHmt)ZL$BQoqa@pslH:h?StGO>3XVRl`^2!>"H%]=pvZNOr:dx-D=>ESM(`3MK"rEzv1$4i(=gOS<tpyDZ^]n<yk$^)T6dJ.pkJ[^kZ9g!nxg:"oKcceS=sIw:RQvWt^m6./#>MI.NwTAm5e7l+?CqbNZ$2r&P4dF2iw*{;IH1&*?Z]E#*U$5[V6.6qz4QjNcbaR_zAGy?.S?M;`l2Ke7Q#}clJ5RPAS2s;l`,bquI5"OCr+=GL8Eod4VkcNvc8OEj2.p-f]3{i_GQH=X(%ZgSIpTd,G&su*:4&)oYT:J%:Ne~D;]vQplMh)smp*>[IwUW/h4f=xDoqVkCfTNctYq?.u^GYT
^6>L2!37ZgHIn;YD5qu:kc*ZfMfe%:;j8eb:Y&r"O-7P:pRq4/,t9>LGFQ7GctL`b`a?B?Dk)>"6r>D-$YvdlJ?pRY&@J&/&xW"P]f($eM~sFn/*7+1;f0{=?GYG)*5+JwzW`<}[$g^_%wU@#q6LEGD^CJF?z?HL|-N>7kOsSVG;V
x3JI[C=V9y+es^Q*Q5xE1e0BCk=ZbaW]S"EdRRa,Q;BtaG^NqO}?&vYt5e9!uLJDacS?xT1@au;62>7V+U`yr7ac+F|KL*Wpg[`q&`m@954-v^jP{;u%KF7PkBhpNhwwW[Tw@KtpntlWOu+o%Dyd7SQ_Z8"2%u2lN(,?g(ByHffYgilT.;z,&g@7r_<;k+yxlZGDs2Dr`X,nai&=L/"jb;VE*#d3Tu6EBdjFE1o!;-55YNnx2E{h~8
7^/#KHq(L~!n42]F&|Xg$R&cOwQZ^3IHt}&"hW%#t|X|FN;&7%*#>nv7%=?]uQ`<5DcR0gljG%x
6?bo%CF3e!-TOub*["K"<}8&ip-XFZB(`l*_avKc`=RXL(-E%ATL8EtKLxFO!Iw.jvtl?@:0eD,]-#D+H-&-3Tu]=ls|@O2JUZb^&7G&450M"exc$,kuN29RFB_#LN0jL8plhTy8v@0SSj8s`q_?6VGa?;n%)r:esa(JCrIW!!D2i3XS,^=]![k);.$ILnL!IJ=gbZ%rv"N&';
		case "es": return '.`G;BbpD9(nk|^~)HGqT/ou.z#jks"#*C&B[zb@Vrl%*pL/^Js}lp[,SXwERy8J,P<bo+E*g6yLtB
axj_{5H5RI=tFV]k?cBMM]qd%^.NfS"yueBwWR@D{N33pH~9F#4N:a8RKD&:?,chxHMoX_6^1_8]$h2u`%L,f"%;J:1&u,>67/&@]"931+qX]jL%xHi/gJa%z!A495|HIGLMd$A5++*GKt)<Rf5j@dBvyt[G0w4iTuz12U
Xyo+HSxOn4q>!?&#T?tpx~_f=(H=aujvyMrie3Vm2n!G9>t6Jodp<Cc]a`<tf7/~hiEKt{w98s"_^C=^!IZB!(]@KwV3vY?Vt}jg39"7q9u4?Fy?ex5qEq]vwmfw4TWEe+BqL!XEMou"NuTJU`"S3
`*.WLPx~Ly6zGaqv`[vIr$-B#5Punga$<}gEDW(#2/7N]EI3fO0|6Vrc,DaG+lSDE%dAa;4j>!1
Cb[I2be#5tUM:Zwg1~J|xj0,SKdGnH,*f/j^(:RAMJi}MHp>,Vm@hM8#)<]2E!!EvC!i@yMI$"8W%kIW9,y"7nqb7v`IyCIr72IC!4``&]

N+BaNI
FbnB}Zl@X(+__Tr.z5LWln">?4K)+h!qbnrTrUSN;16yy1x]}=(qt@
iJ/g7?Rq-$T/5C1*_4]]hl=)</=;T-0uF,VH]0O[y%MQ)0^(
Fgf7V$0[o;P`@3mRMG(2y=!?3+A,vp#&X,*+aJ#OfaSIW#Ud-59&AUtENDdWpvf11;),WpK<05oJ0)unl<uPlBp`bpfHKDQA5"r%,=(eU+rig8L&Hv
wfPo;k,.,Rb9)`J]$0sRsfspVy[|l"#vDR2o*GshGA5It."^"x,Pr4uQ:q7t+~Eu3;ldGSOz+&D~od;A+w!Ql!W[oru4Dn
"Q5g7M{*((C`#Rrmb!NlNZv8}(]]w$f
CJJ=~F+kvF3Sekt*p(au8GvMy*Z;[[(Z7oqpU?w&H>ptK<P.F?7X.gJh
JW^]3ju=
X8e:oQ-yd$;qo7&X"nM=eFR:5.0DpZOA$#e%H<?Y%%-R^9Rv2p^[/4IFG<
w
DOu=A-0Y;8BH
f"$:#.[fbCnXRrX#wa50vnWx`Xho?g%<$A)RP+@2
Y`cB.x^|N=sH.Hl,wf<4nO1[)busc=.8>%=Hx99*(]`BtJB6*Z7oq~$H9Vj^y"R)q4N&-i.GB^$JS64dx%`NvJc%u{nuO7ck0G!b=wMVs/D&9YhwtN7D@_=`Pl.yw+R"b=hrL]wa&:[s!8ca_M/
9>DFSX-aRg+FQ"0`:11~s65!>4+]($c(&LCDCH;}ubv{r:U(P~0d=A];*`=2biB`qgk(-9%]gpXTPMg4MiUDN"YH/Y;(p[Lj4,7]=9sEnFG%tL^Roha|i)c)0=]$iBNLq}[d<n?_O%"^H+o>,x.d_XOU=3HDypu?f8Ah-{&i
+`}=rgW
K6>o}Vhc`:XNb[q/}d!)_Zj^*Ami^C99(6),h8j(07@^qwe
NDdG}E[d-"8!1^[2&]Gh_8j7y!hUcS<p3"Uo{M(L5n_pYhL4qtzI@OC%_uRIC(.i2c$-nl`QrLaSrOa^PstAs.g)F&4y6S,:-m,jqhz=yr-,Fk#B"9yYi&5t6=!Wdg"U,LR5I<@m-8y8fO]$3W<c,MfOmIvMI.A#>*~Z*D=+05B8TtnHd+WNJE[m"r>$zdh"p_$1[@7Q9"&f_/x1Sl_;$6b08W/YLUF+QQUJ~e>v|b?ecU"imI6^f`,<dr;1/cCMzXPZXb@A)o-]
+z"Sdrl!C^*>pa`9lz&#jnBo"
<i+h*v,+PPRCJ/m~_265ENxabIV#B{vYpByVB,0[^>?thpS*fS+1]I4Yj{*g&a-+ND]|$xT<^c;]u0P#[GIouL="Q?p&_|Ybm%#3NAKX.cCvRVg9=?D6;*qPm)poaT?IHk?3]ZOEs["kO"%DW}VP+LDY@/BDJ/c$+f4|c4>KT=J.a>%&k0XVtEKAluP9I9X^X:X+28+WhOZJEJeihK^I3/NT&crXPHt<Rs@Dx&ULJ:pV=Akf3
"<Rd]^By1^/:#hdjoze$vH:)9h]l<~l|Yg9cL+?E;N_
dF
m"{FCMW0g]Y>6
h8|8j^W3`F-*9]DfP;]i0$vO}KlO:oh9Kew0wN9@orh`4WML*Yg$PEGOy@h(>^<;(vtM(dz^</Sv+Er.o.YKA]P(H!!Ev21);UW&hO~fMnQULH$9bg&n/u[e2JA^v:;$8]c]!1,"?jK$m:bP/qSmje3L~]ei2wZbyuCx-nhY*.[e:;l+~bgAh]j64:
f#]rm{nL=&=4UBOX<Ic~[qSw6r4cDm#e%o(lG;s`n
iSF(FdV4[@3:pOp1),)#T_#%IRL:uWa(:(9YD4#rp%-8Q8-Zp/H@&T>e$%0Wgz4aXxk$_$Ul-uI@0S88#hU^2ZdWwxI6@(,6khu1Gqft;`
#I9]DssC7(:?r4lP
dC-_/+6Mh+6.4jCK(|Tx8|CR&dGcDF?!(srKq8?2A:H&U-FcXO<^YmUv<A$&Bz:F(6Mtw#=Hfo<0.-`VmAvhQ~DC(BnDU9%VGv`,A%^St;mljY%IF1B&1SNqOq/[=!Q,]KoP]Z9C_2REIL&YN6PcOh(&`vLBVh(/)[#TJ4Mbf3Ayn:Du%Ii-Mpg"TFb"b@B6%`q9(O1(GR!*9mM*)c`XcJT%;Ys-@pt3Co^kv[,#/P5&MUVnBa=C^h/Hm{7m#>
sTs:&VjLUHh^s=5vl^S`pnyM81-A&>HX,w"$Z%PwmA8>*k)ey4|b,A*GNkgL,y-i;_sP%WTc2&PZEUXrPnb<.
31=5`,2P+@s>`F8llA,a#2FxfW7Z-k2^-%`_cLw@.I>LQch1NTMJM@8k!NdLMF:NOKcQl>S];0Q[0Iu&kP0>h2Col1W?pg<Youo4M86V0FkudAdq_s&,*^d
l;?>W=updDTOVx2F|jEp)qD]S@)v{MvQYdl^%,N9kJ,/$125:_|NP(fm!y}?F[:I6t26|@]>#g6Ju
2Q</RQ3cG[Rp{2z?=aihzyo$.>MFQ
}qHL~L}P[a4Wy1T)MJgtm]y,8?>-*Z
tY4dR8#OrFYK$2*<E.1U;?P.*_62dgF/S)h
:;fhZ{5)0+$cL+lmr:`QaV`E](/WQ=suG*Fh,?($[_e_E$dVjLxAZ[L|B6/vNLcV(5Q8VTBC]^-t"mg
")2;>U%Qo~;o/`$T:J+^EtI=k>,7+vr>3)faYJN&';
		case "fr": return '(Zu;C7oD)(nv}NNH/*=FN*^:Uo2DQ?a3+8H*hGJp*Vy;}:x7^jZG^7`(_u@Ry:i(?1v7OMu<.<+?XaSNI%IhjBprPgn?8c2=qKn1%)cJ_[{%z>%:l=*HS&x%4^Da3bMjy"8q|"Xp?3LUWH9;{R^p,wkA<yb<!%m/j4q;N6w_$H*-41f?qsbc>H?1RJ*du?WN}kPS|J
K
#::8^`HNX+RmsF`Eg8RiQNz%w{o@#u7Nd_YY6jx+pKhtF,9kJ:I|1;y"2G:hcT9+jyS~W_!g92[Rv+q]e|t?u0W:>xKWh6_de0CRAMY8;#dZ!g)?i%xSMU?3d%Y&l^Qv6hnr/w52r:;2-TNW8Xr0:7Kivn>8cMk#w4<OZ3OEC7[,c&fy1kJ:(YPEI!OH,?
cyhcFd%4}Y%x?_AK(TYy>U=!c?)va?U$O9!,1<H=kn>Ho(u@~0kkYt5n@Cc5S1a0eTY@7g>a7)dCjLvI~*!b~W/Je(a/aC)OIqt!=2YQN#q/s?^KXfDp)PPdVoX1[7RGT[PU/pDA_smGh
qKZhl,W_0u%t{P<1=Idp
?H]16]_q
?:;IVN|@Wm8z$E2NetPf3:kOx
nf}=!7<&fkCpfi2D1B}3W;2*0:o$*$3sxt]qg77]jlOiwfIh)(5e+nTIo^+Y1gp-z6F`34+PEj?,9hce.T}KIKt2u5u6(hZ(@(;Y"FRF@JU[@RCgPvoRz^:%nQMg(H6UV5BX9]^T#l/e}j,cF9J"5#O66G_duB`?+;C"5sbV%gU<=S<H9UDoB.>f!.?2f("Bb,sjq;N/ZL:cVguh,uoJDQ?"BG=@,RL0
^Xi^`wD.2;8);AN01ru/Me+q(|i6(U2hd8.pFl:>H@3/H
TQpjyq%xPt?=B"_(3m9@DXM~)_>G>N-L.qDoCdP(ZQ_g2@+I2[g#!F5X:5$cgUu+JLb)P:0]Fm3!JuV3-:>3Xw"YR*h.5$
eRwrW1u8:8n+H[UuG;Q)"dD6=C~s8OC(D3?wo1c8l4&]iZ3f<Cv[P7jmpRAS$$BScSbDYcO=4MN4e-)JH>yGYEH,t6
E&`3pE]zl**yEpGQ4y/H"O2:uDnP,lTzum)+HpaK;!8(IgPA+dU&2hq{*|=-&tG.C&OS`E>qA?u$y<5N;`L$Ov
%(!XH^P;_%B5m:yaQ57^MKMfu#o1Q0!&NY`V9>1Sdp,6OY?0W=?TP=bAq(xH
+^qwSFQHMF_H!]ATv)<d"fk[FI?8G;B"w`aw?mMeV#ps<_Dg7TQ4$7yf#l"w[@]EbP)[*+ksmqS2-<8e<;60!lZJu
O&[V]S,o&.K^kN:`o|qc.JGn.`pLQCG$K.E@z!RIl_f9-fI$BzkSHMXHG!y5p=/bSXn}3(bDZ<rV.,E>Uu"A!ICu^w_&)`bFjnNvKF7OU1*9^/(d1L%6iV:x_!oU+rrJq5XFG<$a.d;ss,*Kblh%;lPC8Ve
3PNc%7?X
l0L.s/=HIZokpE4cPhN=FTr1w=YoHv"e++jo|$_tXD@Lv;GvT?e&UjC$ON6AK3vYay}:)g~IDECE[ZjYb>odTn!ME)ajP(B
7ZumR@J9BoQ>4Gf?wd{<v<X"$abcoGtO;lcHzr
%&..-f^z;+#?dQ2<4PZi?iQ1x}%LWDg+nVf7Qg7>u]Ld#jFHci*FfwV;<Fg)wwk7O1v$E
?wr"a
meJTKR;YvcxE6Ak/7gfoFz3~3wj%S@(}FZ/BUaei
cKg02]bF0hG2ivJcWUjV2;q7Q+`vb4k/cVln_-5Q)Rg%(8vi]JxPdV038
f5GuX--71A(X}1Z$NeQHs:layB)@#m
E4Ak*vOVWY+XSYusH(xb-jwfYi-ybbVm)>>|.FU),*Suet<4]sG})wq?YkmgLPpdCjm`nkipjN*P
8>=Gd_#,t*}eQOUxP)r7:RJ5w7h%4f.&y/[&Mfuez@#vAaU>vTk&K4n]H9026a0C-w0eymifIgmy=2=6EN|a7WF<X_TJjrn`SBT`b:^hyHVFqV6051[b^1/4Ov`;2unm#>1=@G,m0H|%sE=-!Vh.rH&[9jJ`Q7&:FS{Ts$a@Q;r/@P*Ve%S-+n^c8C5O
@n6~u?3e"|E,(|Szte8eZ%TTv9haw^g;Ub_hCeE@rHog?Jxe">({.e_PD%[maEV<U"O;v.+(e7Y**F`}5R_W.o,<Dd0Fh/ZI*X@sPwYEw_`!F(Erb.[vZM$.<TmKV7%I!Cu;Lbxx%/YHetSYT7xnq*ym4Z7w!@(mdo@l2?NIwTimkSh8gOiEL)Z.Xz&`YG+"Ps(<V+L$w#IxGOn>;p
rd,$l>Ipw(ShgK0p4_FZDFS[L)^h-$-T-D-d630JgW)
5_w:o7rAb=}IGF$8EA%B0A"]fXLrR%_EI/I)C+qZ&-TR`7#p06a0mO0a_c6WF9BMzg)FgLD"&&Hvf,LhGGRq#TgBMPtr^Zs>wvzi_>53:!O14Hlm&Q%)_m9&$]j(G!u%=`aHNVN?Z_IZD[-)88[RV>UHj6?:6X2J-h<uc#Y:aw*g=V|G+<T!;Gsq{R11O9Qwu*4Jub)%k6;4=?43yjLFBVhlFOjyz.P%(P}Jl#3B3KKb:im@0sLhA<!S`gPrM?A($fSV#Ucx
jT!|gdoj!q8C&i9hGev2iS>{8XM-[w/Et48{UpIZP>)CIRkdP8x`YjPNy2&Ua)CWnKS{
y7~0%6RWWI~//.lD;IAu.A&/1f++v":(G>CsCF`/;LxO#=Ct{2_!p?{XN0&2%qhR<1jEsbjq9Ba8GD:ugtk5Y7pBylnU=R,k!Gv5AabV0qdh01AFw1E;SgLn<V9;AU0oTE0=3ePHc^do%]>2Fs[G}/;Q3hC)[q%nSTaD?U^m
[]V61?g*"|+pYZ2|t,GCGpUJZ/p^#pfYs.jB]ccl1N<a0**QVcWXR|xFU,7G@oU[@20:qFt9jFVN`pv$MNs,?}g?2=
[p:.Batus7n(%iH4:A:%FPD6qOn_GH
/Qln>mG4J]Vd;]5T1r<R%d(&%t-pTj[G1&3gL@,WnRN?I-!qkc2;>G9X76c/%8.$q9aO9|1ZT-BW%>[M;gl}n/CPkk1OK!@ZP4b3t%d
D%[&ZwM,vhczT`nWLe
;hc,(396@;c5y:]FyOol&g09B(>_1m78#:-cP_ae5y6T3E5)@xGaCd]qk<iZR<zB9G%m(%A8jqdq#s?Yp5T-=Vt/|vid8D&q`x$kb)1Y<mVybYpgf:7]Y"rEQ9t;yuu.u
u;0+eB8
^_wNUWQ
t#=/=2DXO<3Ii3S&8WwBz_wpHUe!(%@4eeztV$(';
		case "gl": return '$ZuF<6L.!/$*#fq"=^V(z3AuQg)k/Ga0tmsAOKAH:@^l]86^""m71Z~+.Mc9%
Z1r!gW/@WwUXQLB35M.A/h9coC{9+E1K5cv[rK96oo6+HneD"z%^WaAq8Rid(v.k$T%rh*$M"vyY*UAb^Iu*8"3h&:VxHxeX*$+0)2VH+H&o%rf`mCm"dU~l>!4aX6s
34}P?@q3CE{v`
gHhpBH3k`C9H@q%p3GcV@oOA^cWn^"Z&2y^*1z)^//zKIsQ"x=CwPu^_)C__HQ{_~l~^DXQMvuSV=L-*kPK:@HSaEkD+e?`h9$>:<0Ao,vL//7GPrnJN8Y$qJ#}^J<e6Hh)-(n#-5G_yWPc33PG74UGlCo.]l=Bi*tDgM0_>L.@"(bH]r`&V][uWGTD181q--3DWsn}I~)`M-JghxhKOL5?Q?ljHHw6@&xNs)$@U!71PWnj9J"@_r%UwGMNi8d1Kcxdm{Ww<[&,=i_qXv;>pJ&B>uHPa-cL_jun[G_.g.(TqSsf!e26ZmGW3[i[2_okV]+E_SK8va[ty])w:OLhf5`_bCM+j/=|)lt(<3#+Rbt+Yg?2wN9|H2/r[4L}OJ`^5O8dLED,h0P94-kqu+SG4IVVB|5R<MxJ"8H8!=Z.1T`+b7tG=nEmEJDeGOp[4k<Clg2&d2rZAVj.clz&1;I-)MC[A/f"+PC(>X%Ndz&;WEq-o}kp4S6R[O9z$fEK;jPv[0KphK>Pi~@JU+eYT+9]RGunm4b0K2Tm]fGQiS?h
sYm(*_CJPTv<ohHJEk4:0]fU5<tHSXKi31/g~Joug1am;R0d4OLq/
N;[)}1Wg.dFsNgX&rGu+*5~81PU"[Ug!1y;"z*b9JVhh9JL)cZuCTZJ;7emiK5oJHb%]64d3Pic$<7$XB[Q_<iTizpe#>N5Itp|./DM"<:lZZNKK-`Y+Ev5n_2kBtWAdXn{JgVjUg.d7<QxE|^RZr1ZF%Xk#pW~
PR3qRRV;@;3udbk-D(8Y[.iyA,WRnuO1Zra7]Zz$~?@%Z*;F6(lRhHLol5!d^O?gX+6^[8Q6>x2Lp/<YqW%"TqS<N;7RI%.DW?-q*=/XJed+^3y4cik
Kp&aOrVY-qQOv-y.iIkjNYzF@?GnJ@b6^vm/-@~!UdFuF
4jV=4XEiNSvoSGJ7y6DG>eYFr1,vu"b4/3c8qGZ*D6%X_)Y=MGYc
fyQ4CCy0^l3+9X:=Mrl%NSBq]B25%_<>*AG]CMnfR4tN+$?.H@.v,%CAd&w0SsY6L^De"74<u`a4_qxtt=$_/!.lq`OkU,Vvt:+G.Jv3w@goJ++)N:@GRD:|&)Q6w8dW]e(XDghuRjU($dejAyPgbcSG*:NB%LXbai3&e|DTfHuSm9EY^AZXAFRsM;Je0)^e2E./FD1~lS@U:.Lye3YTO/*2w
r5BGP3^>e*pyRzoPke;ppK$u
3]$C@I:/70n//KH((:HU$Z5_j^
nN6zf@SvJ:
8F?.5nff(i]+eqGDM>vrZ4?=i-)Fcb_igG}>H6^;5RCw1sB@[b~5$<*C4HL2[&eU2H{>jO2s#30q0h0^*!Jr]^rhk]@xb<wU-4O8]8984n,nA-Qu<%bZXQ`I;xjR
yXeJntwg!EI07&Cj8pxLh/V]uPC@b_qrj=0ad#!.-c#+rC

^n:jI&*tDzawXNvgu
y3^SQK40x)
9OM2?V|t#[i+SEe+MUnD=T8ZNT:MCV]-KbiCyu1rvNK?az&"Gb+4@`R)9)yOs8zeQvACgkuO12TWv&gRy,xFnYels+-w{;nW(Rg7VW@7XcrpJw}>Ul5y5bj3!EWBMl5sj>bj6IW1)KWg$ho2!Baa_PsQ7fv&/!/]3EhZoRN.J&y`!II22QgZjCUg02BnftJ<v@X6&W>1m!QXxI@UD*Dmv#_N-oFn#npGG)Mq%bcJIf?*ZGQ`j(56$1BqhZC1)Dtb0@1:?nA&CP4L}Bt!RB~U%r
_3iO!uJk3o%Tv7Qia>IwE}cZBiBaL?h<::r)i5P1gXW9
@uDcfi=&Rjc"a"8-rQs9"/N<z[?SduK8K!hsbJ[IY9vDc7F*^%L^q8UmV0rYpO*1_X.R/0gtzRoI*"!JA$Hyg%=rKk^R_#M
4N;pt-_K~6R>8x#IoEs6fA~G_?Jb*P1>,3)7&Hd(X=PGI<%s[yA:hk{N~lN*IbvsD=f1/r:PI$G0e4C9f%Ks)Z95MH~Jws/#@7&_`-R0!ee0%$A(Dw7i{&iH"Uf@Uu7wSgwF(i;gwWsuN)4Q~!>_}9<7Q9[Fw(BJE_*FDR&b1z![FjGAe[j5`&K*g1>jK,$9CB6i~!O?N_EMR,@x@[xa7TG,HQ!RVBw-+-epmGU?OKcf)J^Lwp>@Sf}1$INv#Hffj-KXUVOD|m/"~5C9@9v[$=W(1^aX;)oj6`kB55Kc"d}lT$YkDTQB,Ietp)c-b:Y](2HZ0RbU$_d^y@,]9kC_2O;?7rP9Z4*1o
+<G^FP8Yy;uOSLERue)kg=z5-fvvzmx;
1K*xk)e93"h(#1*!-2msAGDZ#0c%xcc~@]M
FR^g(ZX;av.-V65_4
2<^t-p
+YS"ShwGiHFX@j|jt*[&E[h9p/RZ5(xjhAStJdW*|B2eY9`FI]D-LG&YQ9&/1Uo-4IM9iLI_eW9[}LIy|-?ZOqg:8fD;@5NO!ATXCJT2]Ony&P
1ZJQ7--{b&dH2X[8dSUP=HNE2rU9;y4PTM`Fuf$)@R$SL[/l]Kt!fS5V`Dr~_RI]9MriIH&~({^hW]CbQY=l**Gxclt9S<9.*HG.S)aP[$(U7"8c5vjV`1J-^(,A2Nb@jb8Fi.]Pp%KV^c7Oip19D>dIuI]h*,<_u3,r<t0BnwGkU#@i]Dcsr9hXo`;5I<,I`(6~@3>Q!#%$CnJ}&ZFu=K#2XHJ
<
Gp+zCwh|9+j8lHYR`(ltn9^o>$7k;NKd*i0/%ep&rn9:CmaFdt-I()[Pyw=iDMWbn-97$@*b0%t6Ue_Jd]:=J.+&z$gEc6]5d2c)im::<}n(iEq/,0_IwqlwBigNScBGSKKZUhqXxR!@lDqN:zm4o?@g1t!y3FXBNU/zgI,dhoe3x/4n<!&/ytY2M]R)*{y--E$bV+UPIR!yqMy$F9R$>e_MguXTTU["u>c1j;%2#)RC+O8VTfU<yd:HT#<$jA-z"?WI4!0b
|M+5Ncwxm+}OH``0&>;k|o-';
		case "hr": return '$]^@ibTD)?T)nie"XSU+i+&3LCa)Y$N0^eA?l-zB+c!0>@m^N%c#De0:)S^xV0q/huB7`A$t)]iTg$1]^Qg]"nBa(mU"l$)l;uIG=f-5f3PG@A6@!3Wm=u.`lEaF)@zA<tUBMNqGL@!])9F/r7zU6ujA>H%o6)PK|Vm;}eLsrq4CkgUg,1%WQIz8.9f]_Jyc@WWP1d^rf-da%M%TU07Gs_zO6j"Lb4Zc`<n5RW/)o&u4v@}>vf}u{Uqt^cPNQ]@V~@)Er6pW0dY$"b&vDV1x$-6xP"]VAPqbzb/8dvdn]X~fv8rv#U-C7!?hf3Sb@F-fL17k:4Ir3blA7D"xpaGAidl*(o}EI3,k*6f%;nou1lSL
77Z%.GoQpwceu_(~*<7lyyN~-kX/"lkO_S5vuk[=ZMTxL1v^)Fd11{5Lvyve^Mv9-{lD8qs_Y_@Pj=6jU1#XAF:U`E^Qjw@",1fc$+v#:W#WI0@)
BOo)a161O+R!AT~"`>%nT&pXxx5V9?+na]]kt_iG(rxFJGbBae+#htlM).7f7<lKCFM?Z
Z%c$ajQM$lDx0C(yH]+dYU8B.oXcZ:Cq:;ePWdpL>,j!<okW(7u)CX+B.>0MR0/elS*eHaq%f>[NXbb(am!%fGpk2,_A
(MjYj3Y;`MHnK>0^C<>Afk/dI7cwPU
dCW"+3cO%lpShol=b72fm2D*>ow)1.aq*FS0{DNa*4}YdJwi];fsLW0!GErtbB?`A/FDn^xDjx&-"%B6C$f[WC1AHAZonjh4>aYEK0Do
3_.X%,;!o<oN5w3:PQW%dzs/?iuz8sYK;a/wXP"iYo=#dBAoYXj,c~^7$Rd4"I(o4&g`idmUuu8Qw9W9=BrCHLEGd]%z$+K?TV?gD+4!j694OaLO8yZ:45%a%SG:Us?nXE#bjuO<@Qs@I%[cm}q|`.BkR2u%r`djXl>FB11r@o"Yob6;QBOl<Kpm*@V@RC2_8w;rRrD
I*S}Ga6VRy7J$!R70c]uW}NzmPdL?vlpw,w-X}wn,)Sf]Mn61.o_G3rjJhnlWPLp1YXyH&:6!W17l"5h71L|s$53BXoXJ"nhVxt9-Y=(j_79u-yxFC"8gBg=&&S7)h-/5c`w<wGj!!iW`ZS..-S=eLPu/kdwp.NvIDMXHx,-H~[Br3q]9$?v:z(6RmR$)RUeHamwx8Cz
pwBg;>,.&G|1CU3wX9!IH,ST_GkCYS)Zn$1pe"hM6"f^Z<@Y2DYX:
BmG$TQWy-#TU`o
/Hi0_2._5<n-hnZHh
x8EE%J4~1<%yMzi|g1//OvLRv
#Q<
<Tqo7~0QS2gnSSxV:s*?Bk:L0#_YN`GI7z1w@/AD)2ppGh+e6c@.*OH3W:0>3-x47gHSy>tW,V?g:s`EB""BikyHL}m"yNy=8iP}h*XFMa#_&-Cp+~xV,^8cw~YVo#,
,l3+O:hxn**OEOH(&GQ@M&02`Ys7"$c[/g?l;.d$/H,n1h=-<IBaK:Cs)Xb#?GirJ=8I=7pTW4.:RwT24pUuc6Ed"$8
2yZ[VbB+QDGX[:)8-
a_TX;)y7h/ou%[a=!saEtMtc1zyVt|NZPa0(7,@jhu>64@.6O#x:*a^f*&UI@$K@VSgwnU"d-N$|@L4Uhh"22th&jja:N29w<sy%Zxo_n)D-@.hI#u":b^=)m_A#(w9tB@f;sILvx$WC=lirA`>~[$1
YM[!?"^5-
0^V"RrVi4yfJXq!WJN`U+(&!>}Z7g`Lm0)
q(M[@kcJ*;Rj9VR!8NfNU.Oq{;0kA"iGxdNcvQ.^^<(/LU(>@3<8&bz_@ub]+HEt#Njyrm(
,YOF1lQc#UU"+#IbX*Fj9)>xfDzMsw?X#(6`-htq7.ca?mqF3Ri$GxT>F?9mcPF&8/8$w;4Cs1ey<9l_qEv<?@q>KIw?yS#ym?0O9WmZ%vRQf&N@a<>^@2
gS[$CJme.q
>>qu0KQ*`5A0*EsAMPFNRlwf`_3x.4&ABqzQRE(Kt29
@J"Q7ElLwx58B^bk<:qtyVzO3>?+._[%jZXH=fC<SV/out!dg<Pi^OhOz3?"GWUf$uVoFE-AO/oqI#Jf%wk"E99E0B.Cc8CstnD)Vp^U81t7<Df.fC>^a8fjCpLu~6S2If}GNdoE=?btTy2Nq4D/5v&$)h}169_>RdkG~YzfWg2%RQG3_x:C5Kndu?&5EbQ2ZsbbeDtJ9W!@F.H[sqr?E<:bCeP,o=cLLYQN?Vs[x6thCPL^@ALt<Qyt$Z9>JbDQn3X)$UXz#gf&fKlVYyM5}^=k+uv0pfH
j,s(x9?`q=&xY@6DNVag-a2-.naV>:_w[KX+=Du+2U}p_*8X(A)bg,qRFy|2+X}]k"/J4393u#WM^wg.s0UnaJM*Sk*]jJ/t@?I<VwQHf;Fmh?;+yd-_hFJ/u.A/13(L@QV-FrNcGDnePe2bGQ)U74G7,+>/-5pJ:fpro%$(OA5V/KiE=d.`>Hxw.]in18NR<Qf0.ctWDcV.^=yk1(T$oJl1NAHOL:P0#Z
j7K@X=GBTp/Cjj&N3U23p[JhdEjM:B_k[y,!nN/vrNXnnQ)n<CLOf<GCw
Kj<KGmJT8Q0??-6O%GXebi7WyQ5#y`?1Agn8]NuSK1o3EZ<?:y`v6I#2F$po7W#)<IOkDPH>38L@ck6G<YK8`Za*WR+<`.0g<cc},K1yo*X@"+6Urg!
)gs1@-O^23opjw-OcJuaL~RRZPN~>~M2cpP)A%j.,yt+YYY&Rd^Za]$>"K:of:C64Nsfs<HI]uVcB[H|Or1&*I1Cwo,SLz<5e5b&nN!~)T("0Zgt%S"q9SxKQKN~-^jKTv-&ffac.nYkr_l$^G4oh~l[PdB{xT07T>BlHiqzMRJKgh;L?z<`Bi(aJO_<5h?F?Z.UPItl5W(y,?T/_4LPttl5/ck,ZWx{SM("<N:snFp,8`>*>`L:G%>"Vz99[,dro[y`OinK0BI`H3e9:Q[GN/<VP1Z0g;?cb49`tE.mlC;-WOoCGB/2:>P1;oL.QV<Ln0>vL1:[QUkJ%,;QpMqu1(x]!udIQvhkqWd3Y)lTZqH<hA&D!|Z{8}`B"p;&"68fd(G8[KLa&(*Xr|/#&^PF-U19-eAf1o!nwUR$N5>xC>L26PJP-@q>C9Y~B`*7x5C?`6L|D^_@VN,U!b[9<bd]cH.iXU:WG@K&+o"&!u->lo(|d0)Fl;kzZ@Y!+mY%t,Ld):oQm05$[mQ?O=oml9N<Ez?[VBF;N*yD)et.AW6]5yW0<jFw_{"km/R6^F,v/l]3f3I)+~p6tVdT';
		case "it": return '-]^@iaLZ;#>)ni`"0I=-CT[]s.I-#8@2wf|n>Rk)ZA@gE7`"cBtLSQ>pQ>u1YbVveTD<8D$]@sh_oK1h2?!cKSK#"S&Ef({w2KWy{(R#3E{tP+51DHkD&8^
x:Kd68G*gy0N,o.BX"vml!bGtH[Md%"rM%7D@>v,hm=l`-0mq&c>-@kV1BfdJu1S=o/(xcl&5kS.A#=`{Q1Q(=B^?a7`1E=WLAlim
`-k/e%u[B"7,K"+q/W-!s%mrn9vjo"MB.tR4wut-$,,H~"uU_fqo}Zb2F-Qt{E_h!"),@BIi^$J4.>UB=!@"7Xm#nC#5!?89<uaY0*zJ[M^aW_B0L,Eph`/[@[dEB[v:3n],/NFM>N~tuN^)7=cOA6>+Ji=VmCU2tsf?p1itS"Ph=]X#%30_M$Q$>!M&wXBIqy<R"=9eH.i_1X]-F]d
(8+2lbZv_se>",GF#=YeECwdZ!ne[g&=AqyG|t$
+6`X:<l;+Umi8h?6_S<z#P)"/C[R_/KINA<r4+I*=Fl[&yw#hWlX._+[~=Z):r"_UFf+da3ZW,I$^UGA#5v+05daL>7Ft^b%hFuGnbohjGNX-R
)XQ><*Xl$)2^j0iIt~-KGvy{B<+2=l--?PmlX1`{D{%.Q^rT/<BL:VCe.z22pu&ag{c3_X)#jZ1":W4xT*i@%FeP68-nNS"9@)7m[1Nr<b)GVP0-e@kDSJ0E0Y/8%<LLm,)ikM^B<m/,`$.^auxtw;7i>`x&<X%sZH/XD:wG9F%Ts}+rG/^P,G]VC(Udp}(jSxdfp&!4_HSH/E_S8F57d$s^U20q
X8DN?G@8L*Wop80aByAb80rnI&5H_`$$`qO
Op,]y_ybvr{&g?/!WH{044
fc#|MwnSdI,9-WlG#XkI4RUk-K`}iD3f<DuE!!!F)H:;bvS?^bglCgA}rR(Jpx3ZLV6[7.7:ZBd^SsYKQvS88>/hBDP1%>yVC~64,5j`L>nnn5"0RCx#]&`:#,]bBorv.`4|p6E$r)tDDp`nrnC"F39HqZ@trIw3FRg
uwKw^Ye"S,g9VR#u7JlN88peaVHs0.d*k21H9G-q2Q-ueE?l>$_KXYxD6`$?Ws+s40yV[h,fp"&@Ox0-<p
aVnA~u,cBwhD%8Lo_sHVyGwQz6(N8fQYD,{]YVWF=^7*|Lr1WUh#lCWN{U5um^{9DA)9dm$41r5Zs?P>Y+U&J6p)hWLM5C;m?YT$L@/_dl`xnPCy#Uy-2laoPMSOqBCJnC98&IAC
Ra3<km%m`MP<RTe@9uN2N<,[9.#gW6Tu0dJwz)*m_=aMxR[z<oE+NvX8b|sn(EIx/q%kl,q)^z]Kc;BbrFWki*i)_<?H8u(|t_c@K2[arn*{TYOElZF9)P*1NPTA#EH6p?e57?T:Dl.V=boq)ON89J%=ne:%%L1#d[Ya$HCbDZ)S,@n43>kiqS.~,+=AbNZJ]vsK
?.{<%U=Co
h9hH|UW@2g^7+H_J>$8i4$"fo+/S1jVQWsF(Vhkx:=h)b>?xdMpnx+hgUQsrg(7!g:r8b"$/N$fNbQO!:Rjx*Rd?,f3R.g<t<7@]j`V^8yt<TN+<F*{U4h~<ahImgrpn#G3.[;oQ6`WjBT,,8<CY;D.67/^gv-
n(36/GnB;|l-%:h:>G6+8@uP/P2$>-CEUNo]IE&utr!WanLV)TZ%<`*?4xGrH)Q~Ek&9UbX/;V3CZ`f]Y|%E02;AXbW&8<#pdIJyY-$?lNG}cB6`WF-bAciQNtgSXu4+jesgpsn!vL
N=4mC3-I>KMw|<KHBx0ImDC:MmbO7X6(?iPqKDZKH?;mw9ST$rs`e8MQ
u`]h3wbWm_kq_i*u%cb{p1f(wqgsgvf:JANR3)(!K)2K"EH6*H5$*^dA22w[P0sofJ0do?8K^Jk<2jKz.P[E,b
D:w=gvVwZym7Ybz%cTtfnrc32#^o~JpJ>Vq^KVPJh2Bxs;hPB6;UBD!MlTmf)H+VIRGW#-=sGj"fpC_"="QwceS!4D`9)o!aH%@%U<^(|AVSB:eAgG$IZ+v0btd01W:x2
s[
Th[uMj>c*Xm}>CK;3w]Is[TtZmgY8kR2ryt%YeB6)dbb>p
<YkEet<U"t~Y5we`B6`ax$7HFCgO&J>PyhV02UuQ$*pfB@hk^,!%1/>:oY+>j3j1*KDQ
4<-8qE.Cp|
5o9QoIX6U8~yr.t5y0T5Ay;o)1[m+Iln;demQf`Mzn;fx"2=65i*ipLyNG9r2+mhLgm8Gb~ZzNy+A[KD<r.AjiN/N&nviG=6YnOJs-:"ee@ynm6*sS$<4`)MEvqlTUeD=hPK}]YxR./Z%DhH4<z0hszU,vvXxY6`!):%P(nuyy}w0rC^~m5@":soA#J#cldsa[=@"`2k7:]AK1JmfBMWWE-;2s_e<
vrO?bjgP+087e(&iZFf-aIe4!eGZj3aGy`o5$G3K|76+Lz#;1ucyV<nYPw@6@t=mEx?#0IZ[bqmO^;=xEOGGon~rJyi@X9b,HZhqHbub:b_J19eMvMB3=<L31o5*4
^"a??F2@bB)<L>[D_-qR#4:OSg#/T7OhZs@r?y/oRq*-]H}x-JLW3QAWy1JW<h`mO&"*]9_R)xBIR/et=$zP2<GsT0BPYZ+#m[Y?-WX;,J);Yj%-~9;o9^E1sr.gjS8URQl^$q:uvx?ydm<HV^HJMn7
0?O0&HM>SI7hy0qe7055E^Qrqj9chr|2qs}sRq,SgKrs$*$aDA?kRD@hTP~niEnH3%"l).y.h@)c)uXryC:,Ko^r2l[by!vG9<TKn(XW~ekmW#x*YaC?E[K>:P:c(%c_ZJ|oslK6yKN"v1jEk9=4Ojn.}xd8$';
		case "lv": return '#s`@2;zpM*W%ti[]~JJ7`o07=X.UEsd>L`[1o$PY_"*)wvf#VV]"9Y2fpvgd
-r=ut`c>/`M:[iO4c7>]5i/NFg*KhLrOy.czLoJG^(EF:(?e0,LZ6AYA3uX9n>@(vM[wmf_ogyhjXB?PUt:ElZ:;0ec?c{myEfw*kkhC9/j*b2-x_]h_#3vrL5y-X85:/mtN)BgZwaMyZ`JxcZ6^S2RUWxrP4dJW0Cqdp3w2FN*Uh[=_I7E>CO7t[Xfmy|.
6c#9w|jTl(uQsjt.4y+SaBwsE$5AkL=&n=5Qfj,&f`r{=vjR7UhsFW`#,Sv;&RQw*!jx(Oo~cze.Ca%-dvP<xq[Wp9Z%axsW/9mTx8Uv.c!%&s78.?C5#Ms@q{rC95eBS.q]Nb^71*ps%dC|Qi3VQFmrjNe|7:?^D.e!x.S]xe[4Fri>.mOOlp)Y3~8U
{jrU5hb[n
p^=1l7
tppRJH>N`QM4X[/UoU*qjv6(n/;G6`J1sOYAmd$(GN5+^Tp`+Ql{/py&"]pRsX,dxo%<3![brrG9.3@+9nh;y-iBAO/X^X4(3"-[M=HC&es6h,@9;+!Ir-OVnpXMT!9{%WKP4t0#c<AEFnEnH<a$9$
yjyo^Wjim/s=iT&/$
n];wdcN%?g.ZC;?2s,)#LxrB0`SDTPdw*njp=MW=eA?%<<*Z2HxDXwX9T,Rb{:#@KDh,mB@RLs{<>#jI9?[wzdf!E:Vk~J7UPnb&/aW?PcXKkOzL>07l2Ny=S";)o=Kpw!qm#Puan6nxXxn+OP}&L!<Wf+Vkc"2/F6)N2.6bB`ZTEFoZ"qeg&$vy-.8@qAF<F1"$xT}3]]-cXXOu$k{`bhRcM8jXBKMM),g!/C9jjIuj/aJ"7fpH9m56t8rMz;|5otFa(B9=;YA
K,*.#oDe#S/v7F?,OKQ-<Du^t/;+p
co=JWg)@IIjR}Ly)E5?h#M54mwE.O%a%LgB,|=NczugVP5Xw."=69VbI7@8F~,
)DG
2"exw|oDhTJZ#[>}jW]9UPl7X|Bd:abPTw<#nB7T[25?15Q7Z9Wu9Au1GyuLVFp6n,(@-iY*Y5E}"BM3.P/]]COpiIsC
pq#YhfkrDu2;VFJL0m0OwXjVwy
w&uKp`B&&ognRM,C?YO3!|Bd48*co=C6!RbLWf`KgYj>[=ig%<;snE!v
sJFgDwsH]ILpYM
0%GT+qKHpqsw-HI=V`k4/=..`<bMV*R#HGy`$<y$s8*j,@1!63m4yYFbd7ew@
:J+2OBL=I%1p7SWlu&`,p1-w*B7k$g?LC>2_g`%>[!8h&4`?f^axZU@n:wf{(W6KJ"PUR,xdobnTh|4q
YlsOUYo%o"(Zp+]L/x"v+"wm6%E)iPu>DYuD6/;mp*zK=Yo5g,wT.9Yw3,T$]1w
T_[3pTc4Af2qmNOJrNv6[j}>-NZ>l?];LNSG^2;):S(F^XwSe!appV%E.#U^j3Z&/;N<Pc
bBJ)9Zj7-~mXa?pnp-,_^/O<.km8a.4n/ndFe%:C]EG(:1])Jp$,h,m@u>C)MZwAb9GBu|q=]
6Juq(
23>~6vKssWVEn^k8/6u_1t3?*%-Fe_7<3`R8rZq"@0W|YJ)WHG]:hMl
)qjvvvLnujw,h|7-r"G&822rwQrn*)2Co&c@dZC"/e!+Tz&hM{#{CM3U-Yu_TFdeK9Ee2("s;5nm
<t:[,
2/W;<-XKS!n6K_7DKi>cY#pSa4d7b]AI#F`m7El`TU+ThRt-!Mv"j@U34Tg3s8fYAe1fV^v*YK
b88C^fn-Mp>7+o&*%f><*6<Zy[%I*E-v,O4+T+*@7=.XZOD.M5M/!X)4_Oa3E>R6"KGC!|F:*c9}NOi:
|C*rQ/b7<v{a}Y37"(aiy%7&;^Ag%s
Ji
!si)>;TqCoX^pe_`|DFZstpHm4#Ayi_Wzk%kV_PNRF7
8ILxxbU9#J@q"
#ii0Hb7"-r}4BhbkuV-i6ug
{qTKrA0q^JEI|&P_GQai-1vsP)lHvl#t3GI9l-2i;P=+R7Zu=Pk:1eV[U%Gt01yFegDqB%3Ib0W[:+rcN4AFFqH8[aWDsdBu}ge.9/dsC#j$s9(9e5;i;n<9h[!J`Aq9%Cae;Az^8Nv0y=8z!J%$SoEg^T]hUh:cj@|1nfR6))Nnnp^8cE78:TbapNr]6].cLt!k?Yr*1dGuYr$
XYQGxBo;ZXzL@LA(6CN2~=8q`)s]0v2f=Y$lKTo`.7}uh]kF)F$BP,R*&pyVvu`<w=A<.J8r;.vyvbzx18k]yOnef&b&%MPb)yz2huSAFusaFWdwc^bcE+knYe]HImJ,Hk
K"=%:HAYi~k%cL#AdVdGaXG:Gi/!D)m
P]$
M7"/bxL{*MQfNK`c(t/wcM"I*tlo`pC`]LFPm^QJR]wM6P,x+&mVYY-n7J]M2q[Ic@JCf;>;gxYGB{xdKeVRPd#yU@qxcv_M2k;4MLu.fZ*p+@.F:kbSFI;>V2(b4u!6FO3-wCI[aPr4c*pbo"E<:;
O$&2-!oq]OnFJ1B:P@B/|N#pHxT2|uU:md!`z!g^74dU][#h^Tv4~kZ.m3K2:fy]es-
stq
CtSVE*5OxkdWhq%Q9-q2@3"]r5Cr7mS1qHF)0Hdh)3RA}4zhoFT.F=g?KQ3rtvd5
ZLJRjp_c6,N9_[6eN-jOlo"Xo2+"YxFehF5c%jBQj{MMAV
([VLGP|P%(cEM7jLd!6>(xc)Ot9)l$obol</?fQ=1mrc/a,?)10S88;dG`"3{Z@eDdV!$4E+dy]OUR>I9#>H/S0c:Y"FV18)
syI}oc`!v)d6Y{S/j48bbXM&]4[75iJ-tK4m%4ZSG9[CavOx4/Bo)9`T)![*Xb]%/]dSo7ZnXU8w
8u7A19?V.0~5Y@YK{aGK>^JXTN2iX[dZ|@ItX';
		case "lt": return '!s`5hbOZ+:$`sf{"*iW?PxtY?_9rj$-S@y,))4}g$8)&s$mM=u1<_$Ec&j:`56V^O.E_CI4uoX8]JR&=iB=(tb%w|
nqjh~6*4)`@e-eqEVHOLXk_$mSb"Px_Ks&;Y9kvj:@&fWbvU%yXm9R1VY?3JqpoXFY{r`<R[}xnNC:C@##}$/mAHJT]l]^2ruOJIIcHp{jkC7FD.mN),wUw"<w$IX(vxC-I?kX-eD2/z(nmaW6,%%r=+;C/C!X@<Eb?Z@2>U:AM
ruMav=S@e6hW
*$Omm]_$7h%@MMyQe:_T_ykqFa&M73L;hi`(ec22kF](jgxpR}I-`ZAnfPZK1y8o`wuP72u!oIw%(0q@Fp!|yakHm,IsdF[]OLAM]6h_Ke)mX&bEd^-6dv-XKPJz)yp.BNJzO[]fl$EAKQ=_;|e"jp>!+]IC;h;%R>`t
vP/w
A
#c>k`?sv^^nJ=I7Sp]PB@u0Bis&AX~sF=n9pG<k4W3c*[0U@;M6w,[)+Hm<Gn,T`"7GGwVAKcM5vN4+oo$D"i^C-;gI2CMiE-ft_X7n@?~F)kXeQ.~A
P(%fc].FiLWeK)JlXzn>Q+x^ccGYTok~Jrw4(;<WMmlL!"5m"1Y|&2R+X{G1jkB}i@eSN`ZN.A5I"_B!BK7!yw+nXu;Z^fs8VV`Zh-
npSnnQEhtSnwfgg!V$fD%bNA,Jc`:bv5pQ"e}O)a4bCuHm=
zp]AXN{3iciUV5@r7G
2v7IRHl>&.mXCg1CEv?!!cThuiZS+l5auCRnQ,uG&77865`jc^sA=agBnjC=;U={##+yPdo(a]SxEb6vi<PQBxXY71e%QA8&3Jm*Mq*%Y~B_r.-;vB)aQSf-rMQuBHyi"SiLfbV|RS=6M&bQo_ffnenFyawXB+R]h9s^uUu8>6>C^[`.O*c{+L"[m7J,=x:T8GLP84A[:Z;%yN.hRr5h(.5ky.c:"-y^%YJG+Xf3uBje7}6-2(m(]QW4j=^Wwp%}MGyRT<Q+G|i}?0&^;>7Z1;E7=L+*eY$p<scg7o+XZOifQ*>(VP<>^eQjYB(71xYE
dRzb_GmX!/I</H9q_tI3(H8CL)hpsSE3q$#mG3p3a>77R]7PTRyU?O{C?2W0rNlZK$a9LNM86832w_Q?j@IwG^
VYEvLf<sED
`4>9p*s%pB!">A!f.=ha&"koBp?>Wv0bt1@y~VVXwg_daB`#Oh&:r%ZT5<L%wp<9
>0;y$ESjIU4uWI"M+-(>CJ-U-Z(4trS~CP&1m?Y;-FXPa_5/&cIy?A)e(YCUJYR8BRpwPtiy>m
yx,_Gaz3e7I*!
d5JDL8~6[7~>op04fm)=(5U.qN6pvu3QgjQ7l*~&;u!$rAv$x>6g-Ewr@iFDTC@bjp:&b0np75Hi/,|LpC
cB10t^8Ik9)_nQsihM6fM[S)&Aqo"h,Ct<dZ04]Wx0/$8k%4!c1[E@:59a^r[slhYFEViS<qwFTy%I#%N/=~2!OHIsnq+$fi/T_q9Iu$q78qqO
/YRSB#!D=T1332itncw4btv*aT&!7OI+o9`#Zr_N*xX!U7q)RE5[];JX"9N8EN_Wmee;v("v7Eu.0,Tii,XRXEgiz#c1`Yl^V*[XDa6gjn4N^q8.HF)N;k/<CCt%f`de!(DE_,UY@&)b4H97JYosy9r$Q[D3BrS,:+Ucs77";uNGMg[":Hty/ZTFDkSxqO.UZKrdEXTh8nlR`4%^_$Sk.T6j;v^0#-NWs<fyjb|9GretdeVtR#s[9ubcE]"Fin9OvBV!yd!OiFTed2]EN#sRrCKBA1y8#%^O?<[ue]7)]e!ftQjV*hemmMA&bj]cCweZ+]6M!@4T=Mf8{Gm"aWilG%=^C8~*]xqe.5ro0WV@ny35ex.Z~W$VtDW3l90aS3|23I`>A<LG"iJ0t44Pcg}/Y&07b`,A>Or2iioT]w#ijZo1z(j4=YKhG6H7ih*^?<B(gV{2BxXQj;&D%FXFZ<zUYb.hx]{TQ=D3P;.*R$zD]Xu4#gIxjJGE-bGN5MjpkW22P3.Ny*}+hNyjKs!+_wSV<JU&AYGN/E75}7P
(^NUG3,s}X)h2TERQ+f5]cdf#&sM:@~W*+:ZM1&K0BC5ps!S>1Sn5miVbUpN7db:k5:Dcn5B,P.o3W?j"A`kED?0_k|CbD|wcJRPcjU?.W5lQQX<:IP@L-C5NR86Jem$0.HL(b;!w
{o_KvNs2}l+W@NV_[A}T/"RPU1sT=@rq}JO:l#LvmR]#dpo[Hv4jmR!#[K[WXAG?Nu"]xe6scLV4]]8.AQr^%Q!TyK)vT0Lc&K]Wt&cb0
3r`Lkt/pv^~%c;@jg1+cRFk;{WKl<wq9Z2M@!-U)<s$^cw{6_Nyr<y7P>r<KMQc
7+_/Y"HD!t(CCuRXp)4mI`
I|$DG:KN%$3?^%2dDiB2-%3_g7/}Wk@yu?k:EJY40k:0P&pTdWFt]8KW<uGJdNaI#_">,u!q';
		case "ro": return '%]^@iaQCv/$K,r#.J#_;>xd&l;?O#%+2~Kt,o_n6!4DrgF[?kp*m<tC6Q;#@,9[;,VQc;:h1HdO.1x5HW"lhmX7Ii5w=Kc!n]x
-!JHn#Fq:j&bl
d/P0"onVxR$:`etSwTV1y]S+cEK
_5G.l78Y4~SZmd^l6RMnrca&aBK|Ro0S2_cC3TCPZ7/fg
RcR]<2f
xD4;x(=n10c/pbwmMWITcUI~@%I=YL?VE@]Qt"p{7l.@fq*%!^1v]
SC3K=&w7HsMiBWW
Pm)tt?wjA`,8G,mCkSc;"*HXnml":-Rw!d]:$[J/=M(0cKpBBrOgYZFzpNG+Cfig:|H)h,xR7;>=U{rlF?e+j0o_Lk4|+Kx{>sgGs692D-cOvfZFG>M3j8.u"DM4FJFtSMQMIFa#-V96J37[^7u-(;"ab!?.gk2XvV]"7UUK._W.]BywKPmD/|O{""aA+7g]BB^&gM
#;]JrGfV:]YWpM7YmOW"v8{v(3WO]3wJmjj?:!ovl%[pd1,_23A<#2cR2j5GUKjnGoi
]C,kw^mpaLdEI52*.H>)G"*!3.8r|KF?mPJN8K5wDo1.8eA5f(yG~^[duK&8zpwM#>>s%ukf&Y@XIoI@8:@XIO*X2hf(i[w*9*ttr-g$^-f]|:~,][):Y/zm0iP.58<.D3t)5ErOk487&JVXDAp(gq@8X^&r!UB<@Cj4l<@c38np!*<,Zs[Fm+"pP^E89e
HQ*8%ZQ%:>jun*)F<o_D>d$KFq9#uPqM3k[]?Z+V(R$hnr//V`k*40ce_juo<zu^Si4K!r4
F(h{I,@X*6&{VQ==KHWQ)"N9JDS-tgM;)|qUq7yX`/Lg9;f=dhy-LoKIyi6x])JNwDkS.|QbWqt`r@3l3zymTGn9e(T&Tho-f?19L+X+^c^[LG;cqg?,#_Sg%(/qS}C$/;ib)CF=$vNOnu+mPJqPXE$wbqf(w/.|&8!j+h"v
+S6lXdBF)>IPG,cVw/@26Qc*R_$P-bL#sI~KA?NJMLAih2a+N)7Ciobq9^8hV&8x_v[4._AEI5QqvdU0Ekmx$dD=U/;,TDg?X>1j@
H-)%A"O:Iqr@p#}-yct*QmJ+:VVsW,FesY4`
L>ykRa&l&6T.h5e3&d)XrabU3C3K=)n6mz5NWLis/.m|]3kjNT@=4(H2(;#8G%FRV!+lG4tU(b:7(5XM"h/e^Bp/X9-s]_Z)53n>M:-J%GVy/~jU^]EJ_a:%=Vp&V0o[Z{Y",
A4d-/K55f:3Fd*8YD:28s>-%9A,LCZ(/j`y5hs`NMtA:8XR8mtI#w3<!onURP7j=/;Z8l^&:72O-vv;xcO2X2>$3%#Bddia,L.%Xs)%d4^<%Sm3,SZeXhfd;&|]BFOpdV
i`L#`zP2
!ys"~UlhZ9<W`IvG_KX<,s451j:=:voe[-1t";s?VY6hMHCif?a247xyXsf.>^P>0;cQ"SGS<fX60%f%43cHi[BV-JFY!I~;U<X&y01<NT*?@[XfYRnOV#[9#+5P;Q:D1G+uh*k4WSAM{]UT,"BX*ls>a
mJ"O3ZnGe4qoe
vv)-;Bd&B.d<.XBC1D,h>_U`3l"+ftG,GVUgH5<A[5oCF3aVC9]kTvug{NZxlw1XWC@2XduRD_FE};g8Jl*<=/[$FR-]F);^?f}Gv8Ptpm9F8Qd&CPH!y%ILU"8lkuF;X>=?^v0IwI&J8(Ui8#^KbcI/CU4/-s;H|077FschR*?jZGdi?=x_&Dots6Q<^CmKBr&_B8fQAkHEaHCTB^2L/][%-2s,=S%r4bpQ+)7b+P+/8;=9ie*KX[+@hrFOv*l,mv5Zj>~=v:?_-;W<U!*?]JwS{9*`DDI9_s-2wgR_VM/Jl*E[L3t"o!-)}@2ikB{?t>68^g#4gS55S.6(85`qZLimpT^]7*odm9o;EZ.KdZKTYLr#-)*4<S1E=VF*nf1Ti!
V?
9"8uzrdoA]Z>VQWjZjyM!dl,;3V$K*F+$a~sW5(,|.>$6BDvkNAd*;N
6mPU5[NekNF,)u6cbEw9)0.[J/M=="80Q_B_:QkTnK?v:@iGqghgH8bF}r#mEk`3Wik_x*Z_.j8=7o-$9WrbJWy0a9IS>08Qx$nB1+782M(mh0D2F)s6_
)#dQcMZp0!wDu=vWNsU"B@[;N:(BB
SQPBFQx65V6]M]l9/Zq,)mAA/0B_QA;#%/!`?4:)QH2:

G=nYC6RLvl[-Nnp9lWwg@MWjrno9@O;,"2Ipl@yXQiHfJ
do2q"kfZjCj!",^C^dLf#EOuM7P
H6lUr6k]xU9B_8|X#8xk2iO5D1m3]W!!yI<6
K43iP31a1A!3BiRTd?n/msx)(H#1"A1447VnO<&F`~^r#8gVM(g5kd.:nL^L7`:d]_LB%BQ7]zNtCT?[HpFhc)rw-R!i[kwtjK.|Kx5BTV0)I:Y):sN_WT$isCez5]w7m-IZ4Yq3;XZUDUF9AU5MbC_MXeZb(@D|`FwXdO
n/rvK`=MOg*WOPq$v2{v}FXQb&L;[%h8)eDa%3/qk@t]6<x4O-3Bm9*t$/9PB[$%asn!C`yJ4ivs@UELj>n;leN7U
e0TM:H6G"
`?.[i^&u7C4G[#IvxRE[/@O9CL=iNPsno1MK8WK;C-[
$wq_IdSG?.>:uxWy~Urn8=>x^JY7"D1*A!`TbA%%C;nLy%823-,1"%3S90"+Bd0aX`nq#9gz)=HmhY3f&
NWE1X[_sE:o%dX3GxBjAN=vbMF|-g<_54fYumR,<s2)_NJB!2*xE;JB
1mYUd:
f$TpY}(~&,Kd$|[l0@KBQ?>v_?,,ia=!]b`j.*=/e79!;)9Vi1=HKk^SiGJF7-BlUO[C
PP7VO^(MD%%mwf!1_P/gLTA$G4s/+%9d:NoaSP%9n=Lp*AGY7Ri6=MY2pUb5)eC9;ARrEj&i0xb@shaDEbYXn<f5~L8F%Y~pxXUCF5gq^JOj?l2QF6Jm+c6okGKm{X+]HP+-5(!)}_@VlD_6l/b>RK#9;euMNv,(r`YL7mh5$daJg)Cq(4[_)4fweD48c?}JAn3&HX9R`!DRT9r3@p=:.Ry5nDg`%lu
D1y1XGiO-TN9,1:51@6vb3Cw^4zUCpIIHn1B#XfL_bcT86a17T>j-GvJ;E3h3
+Td.vr}@_X(P}"c6sYPsr
9"8A*;|[-H(_RsLRgh&_CH[`b`Fo>a7AQAd"^xI+2mr]5&Pk@DK0%2SUWmwsOL[AfSdE[Y-nI<7Eu+^yj5L+.AEcW[u$Vl1-w>mS9n_wn=E*kL/.VBgTK*?Wl^?7:0*ayY&%=&5H8KK%PFue4S+k<,;
)m)_0H46o0Cenb1IG8ZIC<hZ|_wADIr/(r2Z.rqZ`;cjC]"8WxZO2v=R5VPM0">Y{>piOK?.sKWs4x
';
		case "hu": return '!Zu:_cs.G1JuEnHdD^WK`qo[Mq$nH71?O!HH_hC:{[PS]CP$wI/M#I&I}:qP59`>&)XC)/k3eo$.Dg@b@J@bFvsX]fQ"jF
g0kW
fc40kWYlX"E,k!"a-c>JMstms0HQ,y|bKN~2~ZBM"L26UlV$kM_,3*GwhBZf8$5r`b[5]i.Zy[OlB@W=/)kCjBn+z3TH^!hc3giv~*7Z_WAP$eB<6j>qh11+@SZY(+
IqM5P:X*<avk^r]2:=tKHKz)r|(#N9(N2J_Tc{COvK$QGlGjK:T!En>{f[w
caUAsvm}WJbP,l^#l~Ea<RYzD(t$F6kv+#DV[B"F)#cIq%GE-m,VxH)6LUfxod#;BH,=9
1xw!qva?L]R&Pb7+X@sH`eF=EgBOMslPkx@iXsJBM{JG^21=a<f5LJXkmu=Tf$Xq<~l^px69HObiU<45!!so^5CgT5hoWO>H$uywZHqnb@,1y#K&^QDL/K?}j]U*FvC(f!J+Mxg:B`d^_=_wq?X1t3UtPr9P08]rquNqF~NEU4G"=Qu:`<J,jX;~jW_v4fZN[y&8O*90
kM=T"+`b[kZsfRg$Uw7CeGsFg5BLz6kV}HEf.dSc:?:BO4WK=Ima15(>XrDKZON)NCwa?MU>TQz34.@W.7#3QPVm$W|HKB)R!ZpP8/Qk;4C`IQ`KnW<q:3{1CaU8$B
NhDmq+]^b|dg=L%V0J%O[KBQogG!.!@;J?b*+cyuf$KA^DC-POR}[X1bd5qPi=A4Ah_G)?&Y:S<eLmUJJMulnN?Ol=r7;QR7:DLaWLVKX~D.7iG!;lCHFc4ExZ<Y?*2*xw_Lob6GZQ828Y)g1=rym|;OiL7s8l5$Z)e
p9Y<>QOOnA&MF@s"CVdAa}O9^W[$$$r*6wcd;*Y:^!y5CYOA-;g%Z)N@1aZm
e1xNLvaEhckh(a:$h:bUzk|FU
R?O5AoNR,PMCSD,3{4t%Ms}r^3-"J%C:+7PK*^K?uM8a3768s"%0T-(SL_%T
DPYCs*kT=msL1dUrbR35I.@IY`iKDFna[HdBUssG>V@|j@^e[IV:`WGraf)AiG#L`+0)MqjsT2B7./,W^b:A[$c!%966Uyo2bA1m2.]hAO+4wr5K*YaY4u:olp@x-.
]GD7(4s5u(Q0sr%J4&9l
yJR%N0bH.*tHNY2S
yklRee[i->sgd-%y$
v`pc(CPuiUXlLP=N;8Z$LEtW&@O4C)Oit?#p*rjePYaKfo*U5;2dV!ce/BKL:J8$5%NbP;t_PviRTOQDA*=eIAQc~3W!]<@sty+<oetlj1{O.sZY,]dN!6EFoLIS{$Z*>lE=["rgV1?4=U_m[l>U9KW!r"[rXT
y**~EMcVsBui#%Cd".vTtSH%ntT~i(g%=YY_=k26b$o@uDtlO.xYR{xYl{t-3WlK3"gr1[lk@ou}KKyd1vV>Q}`le/n:NVi<C}M$rXC@xN0&)uB|/M1=q;rZMLF>-CL*Trd^l}];StA|t!%p$Jh(aTT|m!>yBZ/46#<v/l,E"Xt3n]:[SOH#P}:X^_D0BTWVuQG7g{2J5pvr_UN#h)mP<6vYy`R<#).SkxBiKJ&FmXvlePxOh3fs)]-feF_C>^@|VJgT<"FR47E-cA&g!.Z9^7Q,1R/`L?)6oR0{Fv$,TjC79-&rj$l.JQ8/Q"4c-(0i#1xh)`qwed(%44.?Ur
qx@:6o&MajZO:FE8G$Eiy6sh%*pj
jMYKfR1
KH+8n
v$x)t1FvMSOCg7"R*$e<]#23c:7"Sw5L#QXeA3"*N7u?.bHwmFlcw"PK8Qf.kvje9rWK-}d=VJd09d0m.q2TnI^p5;&d4FeA:}n
PteCUOpe/cHXwrT~5YFWGwe"beMD##LIXZUEu=pkD6iUCTd3T%%CNx
Ny=O#"29wU>4k"r$8qK[Y,e-a*gF"qSSq`R^lJ1x$OUk_2
_]#+xdoU]20KpaP9WMB{%lRJx&Y@Oo"=R
h.79:w.T=ajNndwyd!y//4H?FUL+e.gv-Ji_KdaXfL?:a6Q3>wJZjMb<M82z?~Nq^cEk#>
|PP/XDR2*"_;"TCq.5*V]q|5|aJ&K7.z)?n:1xOFKSlCo`s<Q8wGWt`X0R4>A?e)y,Xdbc1X]&Yw<f
oJq1>60G_Ao8f@@N]CS7TZo@G)Rm3CE]Oypi4./a/u[,i#ujWfZS3#4C/u6?jn1`.K)O1m[y(m8@K(rS%A46W4P>$Kr"4DdBCW@>k~2[<F>i35`suNTybN#hGX:IFs.GUJ_nnsUc@.&#YbiI[i]%7K@EQ@#i0;i&Yz0x"ohRTY%@d:f)f}Y<3un6e;n3ScB1vk#mU@FT+7X8[vrS3R3~-&T
o{A)>Xm6rS4N`0J"a},8Z3f2"/j[H)1(y&/EkZD
:($;g7bYm*
BsQrLF?*(x%]$Y<=E_IAj09_Tx_Prbf6&$N8u`!tY6|d,DX:#VK-pNc]<YE/%rx%?dAWw*zOo5=XtA%*DYQ<23T9|$7Hch&^j-^DX5_$^kE<VT].IwEa+GZ7F!yAo9M#}/,&BcBCZOODK_71w%ME)kX#GXZ]Ny{%%)$39OKA%av_%8{4(/}]A$#WeN3FUvHTza^v?Mi"+&:wIxKpy;%n-&;K,QCZL<rthsl8Qo((1hM5;n_MPh+6%m%]Aa&/07&eTZ*V)[Xf^5LNTO68^tSxA>f^e5
CxW[RpSqlIGgdY<U$S&>`;+^"d&lYD4>GHXJPGSr3eUH@z1wHV5Uf1@dm(n_!~);v(J+="vRmZSO@CYdlaKdf4y:iH0/yF6=iVEq%7F@+oit4IX|)oOgU.U?^?JZRCSx(c[7h]"P;xmjTeHP
PUGjnb)mQ&I%gl$DE>,PxLpWLQzBm:qZSCHC~l`MS;%0h15j|SM=d4H[Y3~k4BX_2"AF*(-rQD}49kNQ
/,KVRVp8_b.d*O)t6nZMV:I|COJ=-:"`..I0L.:lGa*<W"o~[K1+1VozJ?:d:OF7*5qO.B(TQ9KXN=[AxpLr?tKzUp?3FTQq><E`Y).L2u0uwZW>9V/^)2$}s&Fi
t6(d&L+-y6lr},%)NVd4@,n>NQ/wO,WxK
0+9`[BtN6o.P?$q-@FP0p#Zti-J3UDccQ-hm8#nj]+n@]"
0+_9IBciYC+(<`inmHePn7E:/UCi6-0K4csa9KPv$15Dl;$7`_E8TJf5"myGgYeKhu+2L18Jx5
u.*Ru7$m8n-;d1H
77_M@Sh6jG%e-QnpWgHgW]{<pBcZ3
5h~L2J?S}?g$<i^ub/5IUuG+
Waq0%DQj1lSp1s[^oL9`rC%nDOGHNDI7N~dBT^eS4
`Mj?sbJ3u.4(ZttP5?D)7O1/8iZD@[[v+yKF"zv1yZ$+hou&US8I=usoNdHLJlcYg:t%c1TqkOh%?DjkBzxQX["UwU+
1F,aNn&1woV:pXwmqY"Yp%**jFV~+6,?JMI&cacZc@io(@Uk_^^YiM7z!1';
		case "nl": return '(ZuALbOZ+$c,/Y9"uv"[38CIa?zYW"pUa:!?z#4k$#NA1DP(9@q,xZ.-Vu?MxW|510gF58$-9e!t9t5WT5aKYB[="FkP,dx+6aw2IwS0>3Dr"#0B/LBO-vs1(d[>^EIKg$s33Z9Vp]sq%.+HHt,lNjhklTEd7:2Sx2cx/;)0UhQa,J3f<Ik8=L
L83|m}KF>y;l+d^u5_&a#4dIX{k@B~LbeJ[8.Av$Ar-PiuMpB=VibCn4t9Hd.n9;R#n!l@`yqT=#wXLqT>Zp>@cQYP^[2~2,nMYyo]C1w~f~R2?+v=bub^5fn",M5kM;
GvOXoWJ?Yoqj3Q8>}jO.!=9b>H"qe+>/dO4?hsgsKx).kMIXWsI4{:IO8r=m&7at+<8#ghmZFyU;aRy6jbc%VXQ>|kX#@Z:%7W_n]/C>
fy$Qa-Or)iLX;1%gHhA9ieRF.occU@s2mkfeSVGmdX`eWKqIP%VOQ<!]4q
/+YkbUISu$:&kQo)Kpwe[9NPN$c42b6rW@-rUSn4kR!_8+%PX&{]|*~_&-Tx,4l<G7+UqYk]fl<u9K[$2xQ7_R<D]c8Lr"1D*PN.88q(04T1;)Y:ommtg+[a&(ymp;"1?4M+L-fquXPKG,zN&r%k=m.9-LJ*GOsS<?QsWqpS|WrIz[@.]O|46tZ/r5`M%rIuL)Tk~JswoR/HUc,R=)tMTH-&J5Tly+WGig@`/oQ9:9-<x,(VuiTxY_JoZ)5YFtU8-X@c,KCM^S(=UWBNL-v&=qX/Mlo%wFD$gej-p]9U3%j]v*hOVaX9cNHSlb^cR@bjT*;9"vKAIPTQY./%M]}A2RMGKQh;WK}aztwP~jB2G9HmVh(G@GKwzmw.yKAdn2K,@$hxH1=Xs*g6`Mrv+H^!Lv|P5okTjv^weH,PVZnP)+Uh|399;O|Oe*x_*rxcV:vVgg34w;IP,0Hp2#mS2hL-=O=ggcM7(_D*eb1,,Bu)(P2l]X>)AJB;M"L.hh_JC=678j9ps2Q8V9889-[@2f{f{0$)Ge2Y}97wC&&<>umcdGFh7mkDeS*i,L
jf`YodRl=$,:BHTF/WYiT1<4N&W}&6xa$U)}GwP|y),BPXiHoXs&pBK
"x7St,+?aSQ44W
("b8I>a`o2MXwYQ/(ETHAdnmy4(k5ls2njr[}j17H;Nf;$c-CP
T_L/PHx`N81kU7iFcKMA?qk)*X:.J]iQ/Bz))81.pG/#Nzve@1"<>]d+[@?>I$J@@`jtq{e[PXJ?YBU6Ycg:Jse"$lx0)nSW#nQ>KLqo_go>0>[y?H,R@j^Z^&f~9~o_2_CVu@LuA]r@x$^vSNaXg5:o`d^s*TCTXI>;1=Wbp"r_]@=9v4RKIhlZkA6.=7
50Ab9T1FPNvoPJ-MK?XV9FVXz
LON<@-2K)tZ$A2=W:@oi$J#=[Gj)}h
]TO.gza;SEf0;kH6%z_lRq,*sdgiCd%nAmU}_<6~WR%+ENgb9Y1~G"T241Dx!fKmn,)g
YSoNH+:h&?3(F90RRv,u{1We{(D"%rSEWLM3?@
&lE>;%/j=VI2
7BGrHmAR5=N>gcO!c:&vQ*"p^_A:[G9xI-e0=XU1/.&V(&xT*D72.ehw*yIu_RNtN)>;%c(<ggzZ|XLEEt7#}EN`!?*P^DythgJ.)/FhAjh=C>VhWgKa(O3Y3c#pG:V&3`Ui7J3R60qC15/>T6P=LSwUP_fo@?}OodB^4ba,S9i35.p1dx2k1+>phksF(Hw!^vC+lsPO;Cy;ikN-zVvUqqFS1N[m)mJ&ni`+>vogoIh__otW|Z}7qPu
HehmNq-J7Z441Dgab:5fan_T(9*H:Bj+XS6*&ouC2S]($Ya?y5GG}>13&w(RJ
5SQH[s2,nmlbqs5y
$a>d^yg5>p.y#q1M]-(9EJ#6>?S$+779WPpP5"ln^l_!]:]:Nogky->)#toyDVFVCKQ169qbx[w88`ENKZyf#iNrIf/-pl.<,]Ykth*F7NdH;QX*i)[.gHY@xoV&6_A!
CVK`k"S8
pVMwt2S`i9[0;kmxb_B-hTNe@~/3T$$
K1f"8FA@kCd)GfYOPy5nmY.He6y[9%@z=EF*O7n6Y)1QPY
U_k[N6WC[2"MP*q`h8)8tUU).ZwpqPyMi2)5k6a[QK3:hZ!m^8!iZg,E]-bVqUkJvYV@*<ux8%e`oZ
%|B[>KRIb[N.856]x&B54+xRti,.@rJ<?o<G=Cn}lLLipx`4/pV35|nH)s$AWy:M_?F6U*0TZt%o2kRe?
bcV)ep&"p.52J*;dz#4?!jmGQZFcdAL$n"sOSr:M3UlsExX9n2_sI5GOIvU_BI)kxWq#NMx`D3C^Pl*Vpc&Zxm5^OzUn@8Jh6Ypxy*m(s1/dEGkOKCv@!8Vvb,iDZ{@xx0OH7Z61M*j#:2Cb1+D_DlWMqzn.VVKx%;yr9:3[X|g[9Vp3dd;JKaAS5l*ZHh-CwO9U7k=et~/DVp=^i0N8p%,!;46A%p12+1hDwL+F10%8=xDlbUg9`u6*k^S>ZUlbr$0vxN&<W&hPN8/R];R:JAC_&yK#O3e.R&t}MM@9Sde",r0QPgD=1RepI`Qv[{dw5mFVZ72GL/$@(/L>^}@df)j}N/Pj+XYW.1oZ:!k0y%b[3P[
"[:]F8rV&(%M:zXnM?-5
pQuJQyQbA]JRQ.%nGdZ/MESRT0D#"HxV-)DLO_x2GifT)xwN/Y9&l!!bx4`dW9)S.KxL/^OCTF1pgc<"X957)tZ#+Vng>a(gZF%&!CwJpr:o6ity@TL
qm1Q2IssKCD^dx@92C@lE(XGHh+v-eATb4prN.n)a,T
19~]=c=Of(Bo)k9$6neLZMLWZJPD&0w&
#ZdZ8""b';
		case "no": return '*Zu;BcrZ+#@2Aii$CAKTxv(nW8>ZSoUSi[oL][13#QZ1_Wr1oa>j-wAR0Qa^My1M}</AZ3k5]Wsiw"$%w2$yspew=jsMF,X6|#&o^OB5(:>LDO[qV[J4&bis6r8*+u

>Ut$9ujm6%ffRgk1/kXeW(/$NTbBd-OSrw|L4j2JcP8PvMGK.wCPw=4TAZ*j:@?i?h88%<2$/DrxcLXz)6roHu<,^u):8o]y1p?q)?`*MUI"lsHS!p
Z3e8l[oW_Ic3[za3EO[#n.*9"|t/n?)g%Ep+AN+O,hSSC~jKP>>1#IQ6of`Hvc
fhQ_}S.$a$IwV"h/<iZNQ)IWoSC5wj`nd#&`V0yBV1[$owpP>iNS99f#HYID%c(1O6EVJ?ln!+8N)X5A94jfV2%OFJ<X>xaeLi]S"e,MnD!K~Qs=#fkjXRpr[YJ44lTO1*[Q7#MbI[b<:eevug/xH
71}_IFT6YU
6]c`]lCRNr^%/A]X.BjX)%Y6SDd<BS2~89Dhv%%X30>|B/n"=v=UK8$r%sx^%=$!"y_][dYG/+$M5E$o?>II%Sq/gaJN->8#d_!JPMGP@ZCs!O:R>8t?UC1#.-=~Y+TZ6n3D0]2"".9~7Xkklz2le]Ckw=U1)(FYQyy&xw[
Y
KPrM]K2.@byN::VUU"EkJjHRGtiBY]5YTtC=n6C^+Bf>-FH!K8?eO|HuukC)hE7QQbR}^C?@@9O:ZBGNrX,H;t;Y7,-Wz$TqCA]}$a(v&R#Q"&[1!WY#b#h`_6t4TM=Zhztk<fx}nSX)0Q=bPXPk&iFLpFT{-!vV+]q|"YdV2Tn-pLNH>Y`lv^hC<~@u:k;Xph`LJ-BB6HwX,N(@y(qLDikPr.4=iGmPr,M*fYVM:MT:M$gpP*e2R@!sMY($Q~N9vFX
o1j>>_=ZFooaCS7nr%2P38[UeCY<^XYJ?IZe14Hh9tN;:!=U(T]&qClK#ZOY_?>xKW#2WRZ_J*:1L%">P%=
27"IC^GNl,KpBK6$Hrq=NRnB&6D<VG%J5,-H3l]nU=5KMl8[t2/H)aw3;:r!F#!KV&a/O9Z#8V-|q4T}W?3#6URArRLJ7)t`dD/|Mo,~,FsIty6#Zl3<wC!nngj&b@jtO(EJ.IK{b6AfC,RHD8).tVWEPdkJ="yvJ5tY2`HjYwK+,^!sM>m3;}djm}h{.NR%nd.n<7GO`yYA4:PMO7h}T!2n3$QQeevex+KC_([^$az%uzSyY)OlOmsL&(f`w9aTxSBKuzOh+1jQCPN(I+6V%MvLE58>qBT);0Q79>(gk7^P^WuK[6/Cu-`bR]0|$hlWx`A"6JfD42m#C"XDDfVhT#Ut5v)OuW.%ZTucFW=f:P_K$-c?R<q($NAL"{IrFB#H637a]hGBr&HyB~be,Y1,fN-A.z/fLn!f).k#VV*gyniyTWs^R~l=Z1AcA<`A];_FMNMed
&:gz$F7-.E+bh#HiEEvde-4PIQU{w,2=KS7C$qU0K2a9LaR?4F_#-c/ue|)}C(nBFJaw[KCk`{0xRP<pr^#S%

S/.ec0p&:6QYuhBEY(X3IHP6[F4f3KQJ|kN&30Rd2n27rZeFQG>=2LBuTCIBLIk@=c8G9aE9k!$nc/=-]/-0_uGox4#CE#8(la@JsG5)rW]!|^{WD((RbEG#}aku3!Y,4H$Ss2;.<*ip;.^mg0Ibl]yvmdz$79<!9vDb"PMoRVhKC!N<:Sn(vCpW]:N.[3gP_2F.:(XOA0[6PHDo7hQW,Cuq:P8#qQJB^KVey<m%%X"Ha[R!D7PXQk"sz2hR*mn>ImZ$KBSeAnCjZ&?d"_^.V"q%JFx$S?bxWR4yO9IpGA`&lyHh2QFLW_dYeY;w#$*j5OV#zkC_B#qR@>*_*4*)s#6pc`!$$6JvH)`>o2T91Vi67Vk9Y8N2%mkFXHf3v[8LokouAjR9{e~qwAkg
sY1SY}riB&BP"s;Yp{T?c.jx[,Hs
(AfN9@R&}(LxR
b_EBhaZ)m57g@p_/(i14,#ZFb8**|[Za~3xC1@UW-$C&I,mbDgC%]vM6h$_)J2{nksEmgL*]7fBhM%+K7Q|T<x8sR*GcL[:WkL+8y2EOB4GZ>nO7KWOd_%[u<AH)N8yr|i:?G=^qJ_S3.p^Jw"H4^
=93$K!md{az</+k
Xq9Fu6-h0y.lhDCbM,s-.o|2:Z7P|5qgE07=f1tyn^sp8ZMfq7(*bL!UO9ji,Ot$9ycWtsz;Y+rJGLg[k1[c:^.W1[lTxh,g=J_Y<I;lR&E&CHE,EJsKKK46,5<E3W|XzUf`4Vmc*>Q0`AA=
"Ec/%>c!.JW0`F-P*t;`*Kqsm^<lOqs|kV",&{8X.K={

_<3}6QOUAg@)0|5<v.3OgvqBNYFQ1B:j(qMgFQ/k
+Qd`IKxcu>;mF:#Y|,qDs?PZS*107mTj^>@9%$;qpdH%mc(!u,>a_vChhRX
c9bp$+.m~M[wRh2[{1O>
TZrV^<)l%4stU$E`VS>OLGdy4oL=@dbXsM82DiUfWu[rWh_
Var+%Ac~NN,%ybKK>_Z97$Mw36[i/8__`Vu1XYqM17JX
*
}Ft3)R_KzZl73h@.x:xjO@1w.IV_+SO"/b-:
:p(@%ka_0}N8%$X<`fd11f@1H4.%Q#(7]Bm;n15Da8H|xKP/3E:tpm6XNpYy]XZ.#{GK!n@68]_K?s_=g9?1dS@c&P4[!fC]
W4tv4%[n"*%^HQ=YG
n*AE|t85!ZU#D:;D,
TUVQ5@K8&B%#w2d.Xiqiv,>gYO|LwDLstK!@bf)LG01?+glv?35Ry95=n#}>{6iJ:-eD$3?Qb[Ge1Zl*1L!MEAX2^6On{8~PM
sMqC+pu,x:q[v0H@`khvbT3A%ri.8#oA"c&:{pM&R!ZRFUr_)Br]iMfwA';
		case "uz": return '"s`5pg~WB#B!$tdg/J(7q5fF;;)f
p@

M3Q@)Y.W,C7R`A;|k+y1=MGfl@$p!#FHsj[;DtCqvcD7w<)vVb0ZUpM2kDAsoIuO<S@_^>)E:pX)kv.ZX!;P1`T^k8;av=3oRiW"V;,KjNO<]V7}ka&|4d<;81c/Ey/aiYpmBkm8VfK7.v@9Z$[Y)hOey|$%DOE^=.M{"`w>=PIjk4.@?2[lw=y8uZFOs+ky?"yW(I:`U]sca&<h<X"4E9WEy"emMH1Bi9L6@`jl
DSWZ-^p7|kI2u9b`jSyW5&*Eb>?KaFC
WvG%3KDL!V0D[FI>k?.QNbPet"4V7iyClT>w0Ngl=j{sV2/5_gxiNVl(7drar7pb05c1u
WHfM`kL[^_5
C8KFmaA<#<>NX0?_ymFM=hz:^`=e-K@FT
n3pujUohnjfNAnW(xf&spHcQX
q[pRhOGKU!{!<"LZolxG91"`9,YUb>d5U"&bKHCE12?CJ^@${"F]eF}<|C|GSincC9}
zfYu|h%B*OG?Lb6QA>:X/"|0PBD1[&,kmb$&g4pRTh6]x"<6Q.MY2aH`u1r#D:1nWFEEDo:t4Q:M-R1<t9Rj
$#D^u2ZuCET5r|%K*E$oobEbUYj<LF&ES;[j-M%t69P!wDy6s$l=B.-TsOWg+UTz2OygnC%>K?4fDBn{:W(*pbq9/k<$!>Mt>`q8^aD:kGNMTV1RSQOpZmHCleK(I@%
VbKkNM#4=NUZ
=%ZGkrno73
3^-]fdQ#q^rf&kNARHN-IhvnR**bh1l*tyLa]Gnj8o92jFu;YqqmT]>zGWmkWcOYy/>4O8j#?{W32;JgU`[l`^c*ncAo%F<:dht/?wx3mK:q2CG0I6Zg=L[jJn-o&;o>PBxcU?M4C,%&3|!|Z2:$f9AGF.ZTE$]xiE^P1H1[gcw@L@76s;y?AfZGFC,/0;4!_AR$o#0kjf4%QbSovipSVZ,$Wafw&NE{OLPz^26z#R(;I/LX;L5+A$ByF/aS
m=AEZcEahCGT$Oh

^YaC=Nm*;St!cmy}>#RZ=[9kI(VN=8f-yZ#N3{j`G?uE4Q69fIY{,|,GX)>vJJ=B56_MnbV+WPv5#ID`w,)&jdVCrvY?vnBNdZ1^G7@o>;T-qC1GD302Ql7xw^Tgx,fJwW;)V?r@aX#7BP[1P,"8>ZwCsWln?QOSaW[K
3XGVdI>v@$Q&&0,$z4H#1O+%b$!A*Az)w;dfz/{)ZH_-1_R
[`h<"%lKyal8b=xn.iF7j/a8R;Du?hJ0u40+LTic~oHO.!qHni{9%@-)OA1Rdf2H,(V9oSxWIpeNz]H]-=_bCoqGCY(>(xNWAZfPsLrNW+4i!3Z1AbS+C0QOQwU>jL
)5a#V?;fp0x&14B"65o:/vc}RFNMj:SN#Js,n:#w%l7Lt!AUOJvb7<3RFC.RJmfiSjH
hNvE7QN7R_ld%)^)0ovi&0`ba+ri5E2ZhYgMD.>Bx#WTy/RyIsDq8ly1#D1h>r=wE^eIVu/?P*4LDEW#f%k1OmrpmYUn@@1&frH."#O1S$?gVRdAX^Nf.wQ;""M>P9WW-KevumoT@EVstb<Z7MdtThG@V4qnIuY.woH/s-NjnQWZv<7+&l5Z32CjRUQ)w`KQp(;#w<
"FBjKI@PZj&q=,EJ^j$Oo0#$5HMhg[Oh}!]M7f5Yjh|Eyi"3B@+I]dO2+xeUQgzG+T=6z4T"Xd)I77^xs2(@?4z1u3G.}/y9j59`hA].+el2nb6%RjD;"AMk?81_z`1oL+jBMt"J4n`3^`"QAow$eQ]5e3JFs?

;3FC2^
@;<C:teM<wi]y|pa_:@K<WDhAnv?r!RAK<8F@iTrS7)<?~*7Iu>+S|X9ebU7=FLf_$S.4t<qCQxllxmSF|5g@v)D[0E-;EVE[.U7m-hM<ok7FcqTM]%GnLL*4j2p3st@4M4-OaE~RfB7GP)*ll$)?%FhyDu7ef1[_I3YfFG)4^:HmR(`qq36c|VnLRFl=~<,Ta!AnuEydzS/.mpjGLw.L+"u:NCciN!&1qs$1U7e4B=cv!thgIZ;D233(^k-9K3_eH8/R|;BH}9],GPj-zP_EmQ
3-_8H?8`_*8j;yk&#JqNm^fB$oo)eJDTHmlsl)ZeILe3p$@i!1"gS!
iQW;<n3_1-kyS>aL_#Yl7.6[1p./5S]L7L,g7@)o8pb
!bEUh?8h06EANSZS?k]i<XG)1Zmt@Yr_(rTm|*ngXwjYbRdf!^*D~%SL^j[7~W]f8$n_3m{jGbyOo8(-F].az&s=VQ3"oiK9~(.kb^J*T6>=
X|u_fQnHvNNTZXDXmLm3OA
L
qgzf"?qCYy5gOh==EoSJ=bzTxQrpeCVAP-AMo8mYU&m5{
E^cjk/}&S,!mOHL!KxirF)nJMrhf3e0;(Y!U%nJo%.iB=HcXh$z3wVo1
cqI.()A7T*s;XO$
PLa
]`x(N}pSQ9)zx&D<%s8y._aVI]q}73Ld-zA:imcn+PoFuJC.&+35he$}Mj!#xpM7;SBbE_$b5=jB6V:}u#/h>ZM6CrYns-ffUj#uws"5=RUsP=_NO=3FGGq_daFCOV1adHGO.xadWOa+9NXHxBW`U>TUW:=
QD.<=;I(sMHV:uKr@I<CY97Yxk^@Ut9?rUGGPHvT@cq^w*Wzsk+Tkh=t5
[VCU<EbkwDg>/N<aJPdSC8&KoHE1$(&=;xDE9k_@wIL7SF$JN~EnVf?cSc&%[.k{Iw(vfz!qoe>H"JKG@6&X[Mrqh#`}r>uhnYlw_c[v;:?O!!7h[9]WoE]%31T#K"g{3A5O4btL_Ex_>*?2).@^G#[OqQWpUK3+rlcC!Qyqh/GiH%s1TRjMHV`|>v@`>kv]lK';
		case "pl": return '$]^@r6Kn!?US(f{#|bR2WmOYw_A[U(8>ZL$t^$Tr+2/%/Qwk3#U0~k=dKh:8!v(0bGgI&v/7Z/fcM;[Qr)Upg`/@[RQqkq^Ms&AWDWBv6c_4dsjk~.9)CF:<s68;?EYs^G`Ms"`QeqUws7;x#H>ynJn:Zv9iKRH$b,JkS#x1lipd3
Kaeflw{IV4g>Ggq13okA*RfGjy.=K2s_SnNjd^0&EqS/>_1tPkpMacCz)7
(4dYNwq`VtDI(XCqM0wI=,lX<|V]Zp2Ew_un9j]wj+eHoKkhrdazX6kRlcgoyvS8wj?LTN+
l6i$!"vEgjpxA}f"CF8XPMlHbQ#%7!gdq.,kG^AKVWlz=
]1-$C?lO`B:bh/&pY4>D98Z<n~M}NvMy^?M.i``gmMPWbws_x%^L:Xl+^)Q`+4i*L,m^H,CZ,~MsCBuCF.VSfjxZI(e)++`PmQ5Ra|L@G8+BiHdc5VAmv,]tq$t-UHBe!,=
lp*tCu7U.PPUF7x]&Aqi+Q
s9f+h?[#M_+sQ,0/kk)o{:&i]4@j1+"abvTCx[[?li_oJUMT^85P%IqS.dVXaJaB-"
pH
?4,,M@gpDxGX,#nJs"$9zM1,0Ja;gHr/S
]UHs~X:%4kd6N8mxJ=bCRfE*MO4FjIn
&6Q#eN*pdj"xemK5^sJ4uP)F$[sy{A`4Hrv@KD0AdPI`bD]Pg7-C3SUJr&r=Wc"vo;]tVJ%(ANMt,G@KDT/DxDp&Q0;L#ek(K!=tiUz_S^7SUVIM*P`6V_upwPRYAwXm0@H"[gn6D)N$D!mCNDR=^?%"/xoa/uG%vK1f4dKgc[BY[2XU#d=29K$E0gc&Kjwk[S0T"c^aXN_jXk5w3,1@!
EUYdA(E=e
mjx(s`{d+?yg=Wl0f8ouF98?IDzefNvA1@rZss9A}.WxaRY3|HCqq-/^Bpf4I?3Yggz0
dSycV!mo_&!fI<EmyG>&]hG4r%QQb@>H^Q+,(7NK1eU=i:?@H%5yX?tx8-3`Y6-.1hyP:!]cbsnemz7Mv:L?7]Bs7_+][}1m9JNM`JN(%zxuX(sU0BYH__o*Uw4X2H1&T[#e)ly`<xo?h]*r#4f#```,YDw`8ATpDBC<M{`NR1u:FA+|Z6MI9R#r8dGH$Wcn9r?)WZ6)][Q<,~<&D470XeFAY8BP]xt|Dj0zW?#UqY@?#,)p^J%I;UO6^5[yV"4(o9!%4I#Jxv6U"&.n8T#1%,JH%<NEYFs~a)Ql=bP$wy)7nsD)7_X@fl!2/`Ra[]?p`|V<I?,2ly#Q6k1Aqg*_]-J7+/gL>oOj26/LefStPR7-UiECws^5:k?8`"kI,:TK.rS7eHK`xCf-fj@httH4L/JC4xE|8/+i0Do8[/tMV2I;b{F7c`z%9EtBc.v{B}3|P;:r<Q(QW(oGSYmF^*T
FeC
/K0Vp:2>/g=X
_!PQO)]7:nuVk?8.8T@:$]D<e2kRNIV`X?x2xARe:[RGaXOWq6@%Xe;kUK1Py$`h~?U?j(h=7M/J>R*+nEEv/:SQ%G>$N!/gugnCU+YJ+=I:HT5lh_wpkn^4W)Fu)f,YWviK
kK,:>=0ehub>&,]DRvAaG:>nRFO5N?ix_,hd8SjqIp3zqvSq.NP`Tx
`3C-PkU;cqPmh$J*o]3)PxO6Wdk:~"SH,5C/-A#&=Xbma[;gduK-~jA9Sq^Om%ZMm>vTkNr;IlAt
atoy"hb{=8-+i9@bsnU}.p9$_Iqr+A!S_IPMdaH>L6X+8hJUaC,7Aro4TUQs>~Jf4Y(|..H=sARHp;88T1yN&1yp!b/.Yq^NG_cP<XDQ]Ej.G3Y6"T!mu.P$L2vR.3g$jzJfPN.>O7)J;zW+ZxrP
D_YA!9W<9JzxJGgku7m3-@<ly(/2X^<94C
:0mf*z**aR"vo-+.$$+c0YVuc4O:&08Kgt8M,1/Yd_Ym[s;g?]t}sf_5&D)6)F(<yaC~J%n:8cmC5d&6es^.e{7y8b$Z
18Re|!@?:-;E77^Z2qof{9GavQbdPR{Y`S6]0sd5^^p(3!X)`KlXz/fHLX,O@Y6b@WYm=MS766c!]p+pkna4}lW*,?LNt7]8Ty|]u4X^977S[IUOAJnolYda1^fN}
f6!w~0]pI"wY2`y1H<NkaNw4^)0ePt:s5u`;A&,;haXZ3WN%=9Ma?/UeU>QQSUA-n,HEjDxF"8Z:ue+VaQr;Fu=VadbAfiQ$Yg3,$!>B8YUCn&O^+7+1h1K0IpG%YM:Y6P(a9#1;03T4Zo|]SUi4PpOPebd*"*bo|6BWl1ccB7RU#]G^5kNIO9&j.*/pNM]qdU5CG1I-b(=h8Wog^=8L8OC
;CurRgZ%BS]1{Z?#Dlm#"Go_[c7:>4L1
P@U[U|iChJKOK|jT?yEGSY:3+9w*"[I)mW`(J9k~1s5G2,=Uo;cdonc<i=5yiCW%%Pt-#N%)D(4O(YWC],Sz;b0pw=hU7Ug"[kyXFiFy,hGCM:DY/@CRo|7BsMMI-kN-.5^"CjAOCg:MUM:0![(z:l>eOZo=#6SBs2`tf>r*Gv5DTt3p%3XkBJJ-lKBXS7q3XE2=_n5SvDS^F(b1n6T`dh5,t1oHPXn[`0V)_>4=cU4V)SCsb)Wk*d?oc%`z[QM<D
45H}2RTZ&*:|a2G;3alf#Ry2*rck[`8f2SVV:PL9gF=<$:o6H>mRe(hbhm:J6BI,fTi{1hb=k-0^+JSAj<wDUcWs7
Wyg+hxUuu`)bG<x},rCw*$Y%o>qT^!(zr#A7sGVxWNL%n?u*qu(k<FA[kBaM+g/u["JYijF/NZw#fv>JZ4?w"SGZ]FLB$zCWF*P(XETl?;yTM:x@"L8?4KoL%DR>E[q7h8.k8?7rFL.9Yw2!qR4`Fye{f/2J?z#c/!/2o6cJoAj)Z[h)j4ouZ(`$)-xFK*Kt!Knnv4;T)N5wqiB0efL<WdZ$LwXXrY.R!J^3V>@G^FjP"?J$S8SX-$DW6`:H[ubSf&f7;+"n2U`iXR9Yy;tbFF/y<8Uz<L#gb]
q=[;ab>.y1{md1H4oO30Cc)E(_Xs(`uMw/+u(c52g$M1X-oP%o1GViH6dL{E>u$6(AktCb+<$Gssghqnr<Al8eDYUN=VZL.9^X=/=B52?fB<WIvf8cNn7kP:._oB_;HloJRojvqtB^3A.0bF$VUgRrK,u?&_)RY3%$=:80uPsu9F[XY;^2pt@850E5>+{<oESMi>FjCcsI]-=%I/`tof,7DdQSR6>;-pL/wb9@"3f6*DQoD`1irO[Y:Ya]]3t>cNLB"uaaOCJ#Ycc-IgYE.=b_#*?ZXvO?/md@aawsgsr]ahF=l>UWp9S77/+@HYFxwEF]%I{%h[Afggus*hPpZJ]FyOT#[@]WjWvu"=s4AU>V%Mc7R!*VnRAo~5JYKTkr0v[a8hnqJ`Xf*w+@3YLivl#1{cayL;&q.V>X0T4m@[HUYSh5V25[Nu
%f>Mrwfdi}&mNkLQ+/]zhyQ:wWvneP[#w_MX63M7btUL%;H]9<+w)ekEJw`Fi:noG[ZwnFX~]3,s">b_UrjA3D%X6p`ek
o5';
		case "pt": return '+]^@qaM+N.Bw(
$%o!1.6$5u0oVDS@
Fr1g0QgdjdU=!EtqQH3[2%/nvb4hx:4
#v$`D%N#[LD[pk?G1Nkb&Z(Xp"r4l]]=dgB|[KBcWC:k:dlIXxKXBkl42
/jq_3UR*(BfYiwMPjkbQ:^O6LJj1R]%oL`J8DAYhi;x7jz$eM`"Aq]Y^3imf*4([<W`_]07jy?4UP6?%f3S:Q@-@Cy"
#ba7/cD%,lt<bZe:D(9*`1hTaJq`cpz#t!X2&Giw%DK>xoUwTNB9@:cl&dTa>orIyw_djY7im3T$w]!<Bj#R+<!_D`S^aQ"PM2JrMKtXkC5ARr
>#?oY#&R-aOXmxS<$OoY<;oYtF%U*I{l9i(#(jRDGw"u,AQo=p4^fqAJyn[lZKCDi+zm`bH@
j{:5XA^Lh06Lvc,cLOyUEjd/7H?{UOj#bNNC8no[2;a)>]rE]L]_J*KsLA4*PDMD$O]:9K"[i~L6*)^b+D*~mA23NvaxS2]?ULCG+?C0&S-q*eo44L
-[ss!@6/cN]LKH8^9?lr,7&
Iv"pN`$$rvmhuSh>a_i%9({Kp3%7HXz;/!*o;Y~&@YB+,>$a&#a7`<B`^sRk<[D<=mINE=iAE7L@_XaTcX0WHhj,2_%L3W=35/C@bqI4nj@1eebm/@RCWPHG
M`qKmjHjDW@:
J7MU2H1_a^d1(Ek2}+-_sAgs8nxB$8]tC?~d7J(x)v%qMkJYTFGV!;GaJhdrBtYM^+6[rDChUB4(>Z]omkhW^6UB7jq^i$T@OhxR$Sm!"0KCsiabld
pc"?"[Fb!qhLK+H3JS_&d,H(a*0};[_~nj$<lwC9&?&/p.BoZX#/OZpD)HF>dUV&%KS(94:KC<"rg*M<!,+r,;+y;4tm7&N4/nO$WiT`g
LQf,9ApLAEBfG.6,cYm6]y,k_+&33.NPl,TRWMp_K>LKoNj
^|-|_SVqFp]IfBpkfb7d0=s0$@cR(~6fR]mt;`3LbN^Y_ne^Sn"n,AF}L#c7CC=rLP1N([8hV`mix|8mF@B%cu#AM)5X8#0%AE$^fLb;a@;BmCv.H3p=h5E%I[9T]uDek0TAa`Im8Rrwr8koZ/"nauc54k&S3-<aGU;GB[S:4h88<Sr:C[BAjv7v<r+NDSTRRv
nRG*^@bSEFNO9q4aiSbStil^[*qVJJlomX|d1f
12To!bODi?D
SKe%9~7]5f,Y;Um<$
oO:O*Wor5J7XX{.HpYPQT6`#fengg4DGnQAvRIbWU1DK=#`^A/#Sp:U7;C.@?e2Ro,5=F.HU-{?rsEB_/@y!aZNvS4>Qj>tcd
U:2rvgH3Y#A+uQxcmv?*6q1K_RytrF`U1.sMz%W~yTgD,%B
Xr8x-%+/Z>&0G1Xx,`RH)YR-AH1l%G)?v[>,m|y2w.G+N(:L,(#Vh>8Zd3_bu&NrWX+a
9NI8a2])E]C_4M!GbyO9Y6;V1,C`3L*,8%kVB:^N^Amd4.

47p>*8us{2+
n;Yxd$?$Rv#+&_AYbGeohT"wX`GAP.`X?l0KXL}*2o5BN1_6I$IVQb$%[PKP3w;"-!="Elrk|V"RD$QL^B3y+GL#F,VsHYpIo!8hhO`S[qvhDtMB08gNhmD-CJfo[996G+n?orkdSAf5XmA-wivYwn|3vZ`-GS:x#)R$$>&Gqn~xTs]nqclUaB.[
H
R[p&@)J,k~%&YR)N5*A~@vyI*U<>>(-foRk}If:[8U3nJ%AAHkWaEA];#a);$~&Q,b!=TZu5kj6Y^Hvm:#oK*8N{:HTh"8m<^s*y9eOtVvF=<eHt^WD&XCQCf{5j?&q<#!)Kh[!FRHT)9{EmQaY6;!My;)5*F%A}/DEmQKZ7C]I~l[RYL"Ec-+rCm0H6J*ch(yDXXV5K*F6?#Vkj?9I=:Ngeaqwq0GJWZi0^[iFega)pCX#OS|y_8dTB5Z%U^jgIUrv1sLyu!S`8-y2F^7[@X1hw1*H<Aw-U7g?_QB#Ym&;/ZMmP^Haj.8NTxlC6f]/b3FrdyZWaqVrUR-WL;#b(U326@cJ?mu1C
4h#!9u"_hLQnR
d8v8~4FK%)Y
5N
+|%c5aA"%A%KI%d6mE%~1@g|i8TZ[?mJMm:t:t.FT.y5Y9Nz8CkUr:`4h5iPAXwNK5A?t1SvEO3oN5=5>t:njhA5Je9rB8kJiUy~;fI=g
9KO5[$ciZo"A6Qv+0bs,9=,0_,Y=dKqJZ2ck5lAlVLA%"=^0IG:JvNT[o=e`g{"M"4=JIvv(cWH2`Sg2KYP{jVaC0^4d]%[-[z+e
ja1@VHs-8"W/D+Og#kC]^#:<q"Lok,c@q^#V]PV-Uc7z$/oWAF5D|V/Chgx*ZM_sVX(7W;`@-DBK4gdxsosB^`>,;uAynLO+%uv(r>Q*,hp7b=/0R?A4VM~3&:F+rG^11YIADI-V;OpjEt"Z,_(,s0#.q!P5NidveG2QDTkq#?U?QHaGmZQm.KfS.2k$@E}^}shyD9gIR>irNlcmtpgS:rW0v*9
;"Y(}$zT9]wV:lZ8d;V,fqRD-`bT+T%O4co[w5rmI]r*F;Yx"TBd0^CE4a>_9Nl%7b/mOT>RojU@R
C@1YK>)FHSg`"V5Jf/Sg.a8k1^MF8]<gqS.,ykodIjKQYP=ELEH(t1e[lSl[#y:^O`6F._g4!E&/D<CF%A|$&azCjvgas81-%65+FOgOs]V5qrGe0
*^:?+gq(HU6.V"M="1OKrqaw?/NnoJG(p$ojy6F">!4"NPy+&>t3xCPs=MRq-/B7U96&:XYP8n$fFu-2z>.ZWBNb7U<W54KJvRhtDngbiZp
rp|"@dzm,+j8Hf}I34[Qc`4o]`:%`3-Wsjch,&7kP3?IS6hty6U?
>i.x0@/2I}]Z&Y$-"1Y$SYb(>g5nFN-y=
F
[&X2boDT$xh%:{HC[dG0.OuEuU
sQ14mC5g^?I5LNxP~McZpVJKQ[<xN=3*/!6/D7wUX6+ru]a%V-8o^vC
Jr$W!*cAd.TR?W:Bk-F5@[ybUCym}F@_lKs9.a_v=FOI-Qs!Qg9X}m^e8l$]hIbbH9#LFY+sgi,^9u2+mWYm+3ES#aNe[A)SM=)9l%&0"1WmEcYjC3J5PCRjPu|1>S|i,Pq5fcm6nIv:{-c@62}24r,tX';
		case "pt-br": return '!]^;;5HZ;/$*#gW$><}@>i%:>+omFd2@pZhn8h`ronXdtL)DZ)mT`28!nZ~2VPrCgt`mQrV[k2@9OSO
|;3,14S
fDtxla^V`,EywaE"&JHyAkvq
b+Y*5Yf9M%!9(?9pHD7_GpBInH-}k|4$y0ip*z,/VR:zIP6BvN"[By9Rv;DndrMsJ)N|G)b:6}!MLMS08(_?BdO+KMMJMdQ_N&(hnfQoef59uO?59B!_V8`_WD$sm)LGd!yfy@yo#@K}rYpC@MsqF?C(Beb4yF0n@i
b]pa.g;/a
u_-9mU|21wXc4J(Es"["q"KQqIJe?*Tu8B"D^k]d|"nd)4$2XMyH20,0l=+r3k%4.h
e%/8jT)>rXa?i,y<g5teQJfFHeD>s?-/sO6Ix`M0^=9k/B_gMo(.+#SiK+G@ou:7(.M1yZ.{8-7oLe^c[&odD(8x?oRQgB-Sh`IW5Vst[mqnR2OW#9F[ou&7
)Jhpi(0,S,8IZsmmKh!I9bn!M&8e#%BY+p_-G1v)U)AT@5iB0sKm,`cl{nbK/>"Eu=XF#@u%ec>X2sg@QOWoidF+^ixnO;fOrQoA6L2
>Mu`)Yl@anE<vuak
DsO-HDQtpoUl0VJ76_pEfALQ7Qw=EZa.h)idmz]XZU/kXbos,D@o>2x[mFCAc^>ftjsI(NkzD:YPyX&ZUE>(u,Oi8:feGc?at9ls3>NJ!8,*Ft^
.s/Xu>D*<}"UhTmI#$=[Pk=8GaRp%`^#wYmjWUt&.|aSj3!vy<pg(O5S<~,jZORRu{QbSr
3KC6as31OIo*~KfVqQgYrS6#,VY@Rv-`MfN/kZ^VvdH4LPCQOLKYjggC.4b4FA%g8K>UBKt?_Qxc,y&QF"+*OR<ia8U`9[1lL:3Hns+J,,<L59%lT7%fz:.NklE<e=DTQH&r-+6G-/$ZRO4BB;/r]Vg(>A>hPM1]M5?YeL]>D.B-HwAOf3Y6fF#mZ(69+$q^H)uu{^(H0aTbWXMa]C&GFCfWG"Bb{H5pBXSdq5V)hw:QejJ@-Xu(89">1;J<Aqu1diom%_[:C;>((<8<YSdb#D3a3C0Z|^dMQC$1Yk[
&39RghLokDLg2;9/m[u0x2@Hq$OJ~U7n.9K#QPEI4-<-njk[sG$0V*AW~Cdwh$Q$frziu,$]B?L*O^]T4Y3EKDu<RjR0%OU$i1No(:OVVWcDo5z7Tsu[ho(QGc.%WY*i3I6[uGV9YpO6=lxn_B,,/&?Gw`
XL#ed^#tV`gO_asE;rd9:]05Yhw|ns*>nX
=nI).z&unpsGJF+DQD15#@4:~t;p5MzD_A|]%H-;0(),[qz&EJ[`P(MQkiP4,xU-A%69rUU_.edEVw!A-EXSc+?YRoyq%,M9bb.YTfJM!7ooS1#kKBxxK=-X3jR5zOYB%[61"nC!N
1Bb>!t639jLdjP@apjK*.+wSp$%b{(V2yJp<`a>C_[-HF1g9:-K`xHCY/J5FVJ.5b>K&a<O5F_6ylDd%jukC+9TOgVq2r%RJZ"7`UF(_Av>Dbt5CDK)#q#PeLo`9>a,P/7Q0_XaCa-unnOi@?qSZX&[Bt!b9f>b%ThC2]0>3Eu1(Jy4rNtKG:"cNsH4K%cg,z&Yr!>SlPLz
=tQQ*lqUz)q_a]8YT-kR4[ls)Re`tm-u5$?tw:.D(ZyCR#c=YH,[5)9FtQttDu{]&W?e*mz!YP5+(Za<Ji5@z[qG>>z5&#N"#+AS=i(8x@90Dm|[5F7X-AL_kvYq>D!,/eK.L)I_>y-^.vd-<nl4$9Y?RY=/Ke4,Qx[-WU7>~v8r!n"8WRY#/Y:`xel
JSh>6mZ<?pIH[sP)ndsCYCmpsL#^m@h(o9fA7i1>^:qLmS0]4p:&-m%_{*q+7pH^SN`iowaI.DOdw+*Y&.>I[RXncQ~t.f`okxsyb:o`J"T7G^p?g&GK$mcUD-kEK;MH*PPbmZl(=(!vwNf=v@#m%"i.J$^@+/$bK%_JdY:5Dxp`ouV;3"dB]z$VaEiVS+_"h8K0|Ht$)9mu;#aZhs<&v7$vafpQQB,TC#J:-?Mob2N=]lajE_xEnuS2"=HReRw$+4bvIXUJW!tV^9^xu-+1CSi>2<LR6vQb|D:&|
{PG<
]]KI+r@r
IjHC7B/?Z6=9n22r4V}gy>rqwh>`Bw>ktRUJ2&q`8Rx/o629Q/@3H.X+^Y`)"+k6,.`dbS(a$?OqKyA;H;CEIlc6ck.icy;*zvL;EpeRB.I:<4F<sR_v)<34^q=aD(}O~E=^$;uN
(;;-(ako-jn:riiC<Vo,B[>AjUX:N,/;0Ym7Zkq
BJq+4<i0Z~nFwRQubMZMq6Ll$J!r:0@*!mGFK#@pj&`SYP[BC{[>.Vj@?G+QC-ePj0&HP5/~=bUod
14Vy/mD]=(rB?-8)%8A:1[STLZsRg+[4ben?67n-&jAVkQR$
f&"rGmW6y_R-l$[^&W*[KxXT)w{]Im&Uo]lk4gQdA@)anE{AF2T)BY6-~,@1qTPoeY=s:qca_:$"%]v]:P90ns=RsfW"1w):|db[9WEv+mHF2O22J.Yn<_
N[5lepU"3IuQ2[0"-KE.%$KXQ~1q/SqS@b]MOYKk@rLt92?NUlW+Ia>(tvvY84fyw9(]C~u)cCV=X`eQAv0,/4j!,5[3BN==EIA(
jiJ4+02A5wXxM1vAn_o2v%up.T?&`%Jc3J>[S<)yq/uqRx6&z@(HM"/`5
|+0-VIj3T*s,[TSb2[@wpDlD}iO5NWk:foGq@@u7{j5V,d{^l;69:_Ta)pk1
>rMU>(0)o}m8jr.Z.3q8FEH)+/I1i[#Wymgn4jN-]CN&4reLBI;TxNiMn*gs>KYHD"q*qs.]TY6^1yKV-T+8F/Dj;OW>VZk`cnU;[[
P;]JDPo1jh$Y>=:aMEYyGBTyoy0iGY~=jN]*N4E5
!.8])M(}@uX6jVN"7>qhk;Cz%3?n?i
Yv87]q/<a]7`?ILK<CQ#8MoNPKSmFoh@rL}p_,AUf(1#-Ve*12zTp2cKFI~c*!<I,6|y;St*&#(sK"[G(Iz=^bLDgJV;1[>Tp.[?1
XvNFW*]PZ0:i6wUClZN%L_+`V<IPS(~1Si~;u1)4=>B9|[r(oL`GAuiUN8O2DkwQC"m#LH=JJRE"njdjRi3,`';
		case "sk": return '%]^K+6OpM@W!(ie"]@dHTn@2yPa#f:)95KDNNr!e`f~9p9].MV/O9r~AJu~Ng"rieko2S@]J.M{;
a}_|9}^AA"+S
s7.x[X`LLqiMJy^5B:=_2V-w7W5m`=SczPK0fL/rI=P$?MI6Kk:dUAo+eL:^clAw!S_&kl(XhyLS>o"f]RXDwtK0YNgup$[4Y)+PtH.qwRhhU"^8}Gkck1%%:*-h!w*&O5^]|JiB~;UmNwT.0@|nddbUJ%_cUVIyzt/z%hYE%,<P^7auSudn+6tcvqa9YJzo2r@j/Gdk(k!G}!LRD.2XBqriYqF`o7spNqd#ljvhR&=F%/MKgd3(kit9b5{QDExt7h6msx(lJ<>y|
["dJIla>O[Zfz14skeu:[t/Xa+1Qo.qt"BB
A;]Yp:fjB9pp.
nkVVCd
]/DqJE,#ha6WXyP0ZHJNr0v6FVH0C$$=8rJ]-AVqtRP1KwtW+law1qe?05FA_5^@wSB>k)@uAF9VrgJgu4O/(yc(bB+e+JucE
BScu%5OqB:n|e1+T_K,rBdVA:V*k1L%GNHcGu!sgqad8tY6Zgt?(Q3@VI68F;"C,U~(w0SfbZ},>L??)rUnFNSmgAnlhe=Rc;@#IB7-}_~WK18WOlXtXAQMYJUaQq2QG?bi?S_aT$0aPS::;nvSV@_iYT!NRWZ$slNuiI|cZ
M0vI|0f>]mIekJT,}P?sLUkb|4]j!wl/}
_"<o1D=Aw/4tMhU:*wO^/5g`(0Y>,C
DR96kuYSILT`6k+zWkTG1Ea0SYVH]sISXmj0o:9w"60kXvT#QxZ"aD4JQB>hI/H=vkFA8,1L7d6H.T+FL/d:l])r63yr%f8}4
DyRTlof]
{vug;Tzq)-H&
ak2|MwNL6@ptE)azwwt(yA"%E[J5J#dx!G_Jidv:4fG)8,S4wu=e+ST{<UX1T1wfK8+#P
?KZhYY"ot
wQqu)Z=EL%
]O=I5Wbv6;8xv(Kv.I[vXFgVaU)g(BXWv)Wpb?nV+.p$=oPWKEdj2<W8!>_;9l]1!XGBUFDcq=H:z<HQ|WgFTVkg)!4Hc3]Q>;(c"![bf:WZI:0K3_<!kIS2W,h5Qi&rcK!&j1cwPN5du3Yf^be3]PjlzT:H*h^bT@N-=`d,9B8J22?DD7uNlHR2;l^(s3SN6I!wvF
CmDXmig#N]bmx1H"YAZyoO5EW=irgeh.UB[v7<um5D,Zf1[5/Jhf,#e03>S$/.t)Eu/3ez#~lcXy@jbF7_-{3T6*xosBVHNBJK^/)TI<IfC}X5&ZOY=$];&r4QW4g.y[JFWWc}q6`s5[dhfi^.O{U*u.i@^b!&`Y)ZIg5JO?#J.%M]GYhrHNnud2+,Mopl%X].$mFh%6oIbihr+G`DVh43Tcnntol2/Sq|KAV&^8%m"E8n:COXq^y|k!3llI398Y%K>7/81MAtm"X_w@oesxJD:F.DA@sjkAx%)Gn+R!P"CLO_8xHk^yZfeYRx9i`TJQ*nj_R^vDg)N&nG=$h(6<%>Xond
095Hm*D?A6_Cv2r2X;u1}-^$EoA"B3~40CLy)gKLyc_budgN-+XyU$/-gVJ+"WCF(N5ZWurcU:6OuAZ$l!io
,j?le&;3!QBR#<Woj9QPw55[SsY25H$F?d-D.&">hu.KKMs<u[/G.=:5D[VB"!
`Mn0a)jJ{
h$p!@Ch&kSj#J.5u{+c;Y5h>JTF#x%cHK)lypx|QXc4O-(nKVh9[~QxKF,=XM2DMwKgsGW]Bl^9NQ:!&|3c[X+/m[r,1EOvTPOW_-Wk",(4wu/{I(,N"?u;IZv$N`0Kv+La;Y7jQQ-?N1N4&nfI6j8L4ufAiG2.<uJWS]"ZJ[Zm/`:m#Kqce"6{gi4W:k@aEBuO;6K485L9qv3g5u9-m9kX8sbJ%uBIp9X2P~Yz_0u{&3-mqE4gIzAk-:$JTT>1Y3@d^42k$9oHVJ?XIjD7;&HFPp(
Q[*H<G7F"5I~[47CPp:+"A#:Pk$lRoR6"aJ!,LVnd9j+&4j#_Qbj"H&8/QCfSMG.MhukO9:nqRk.@CWQ>T:w)G`.7:Xl$hUQ:UckhUVS5jU[9p(ssheuxTSM#e/
!;u`rNZ+mH?Z)oButHDb<He+uW6y*9lU"*fv+2
SryjWW;!#E2on+4j/aX(*Tl0x*RKme")MCePIG[]xWFQ25#Jl]EP-HL8B&1/W=

?7@2tD>"pjQ3sr:7BDe!n%Bs@y!/;P<Ml16NT>gn:go^yOK`,!9">&UB!FKuDF6N$dsj2s6T+*/"IOp(bP~w;51e>9(8>NnaI%tigT@OEEZsIa>e#"pW+=9:
vRhMU0"<IFaudaYnq5v;/Ut^Z"7Th[&w*"0lr"t+.kqqyA#aQ"u-*v_*J=uim?xPFmsyGl<,+
,&n/VvFoEhGucmd1
+Cq[6G5v%>R+LV,#21s<mY$+r*A]gfiDYkz4JR}[=`uD}r>=sXX.X-_ox
[cR/%?XO%p0D/M)DN)gFrpaDd"y_KA)%
QI<vj^+T0?(X)v;sJQyS<?+EQ8DIW]@@<j^],mUT)";/boZE;=aRhx^~*=@n&`ly*s>Ii!*o(dBwsO_YH<jiePlr3olMsjv>x!r[jI
JnaaY8?bEh[#U_=RWOo:+N>){Qs0!^rs`qE>4y_y?m13_/i]~Rl4EK7$[R6=:6oYr^OqH)W+-VskcN:T-O)TX?+1"<n:/^D+zQx=T]Bp.uGNm*$C2G_clR}B6J:l{doD@#KOkBu*m;crpVv(^c2MPMpKXLbybv@^Dxrmzok?w7gBW$%k_]|i8*k1Y%#PlPDmCS4P>#UA^U|QU6A*a"h+/x=T/^
"5cvYJ<A#de0jeC*ldy+0{HP3|[nTy#inO+"&Eb+9p=T6@DBwX_6x?L;auFVwp+}#j`$YwGsV3NK,#Rzi%OTP5T{&ueVs&W},nRjq~V7^@bNU{`#<7,P/Agi,&L9Y##wl~VCqoV,*ugud-%@BuO~1qwj*Nx}h!7A<G_]F;emV)IDPpG-QT^WN`TdPXZ.
+F~l0KC?,NW)>RZY;sGA%?=[j*yW^C%G}["ts&R[lIWTh84UMW})O^-hPtsqrdeMtb$@XK.b#N96c9!J&Wpa?&-;Ey[r8cTHq,^
42.q|!.<qc@?^b7o
4[k=C`CD)*0p,)@ej
Ji=z>2B54([O09MP:g2nsx/AEN`6^FdE:tcK^1g@peG#cVEV5r1EZJX<[qw{::P!hS<|+#&B=*q*QOElGIbpBk"Pn%amg>=($!r9no_`D>2!^NUj*dj"4c
DRfx[pQGa6FkQ"$3}Ot`g)8eU*2;tRmco/PvO[7vgmU"Ix!0Cm_X~Xt?iZZ<Lc]-qQ|m+&
d@PP"UuNgsV*>X.*0,a|5I"#U5ml-pDsl&HU)r7X4c`j.spdD:x,!/5@]%*eDp?T=3+s)wjv?!V]04O
Zk%::9Ygdj#t9BJ<?d7-kLj]`py>y_J4p<_O@bi
WvV!)^#pnr($^JXv%ub3k;9$8XwV-u51:Ofmd(';
		case "sl": return '$Zu;:h"DI)Q*#i].RJh;,CJw?enQ%.xH&)oY<npYpTP"EL0"<@H+q&4K3%HN3q/^Q-qCoyR]NvjE<Q*BE$>8M?Eglwp3t#+hNsq(-7Ooe&j"esYA
MPRgv
,-R=s$WXqQx^dcb2tG5}n1MYBeiEnI.8.9xW6=ocR0Fi@I/$td/}"?iXGn8#dZHtXsmes9,.o7Hnn`b[rD!kpRx,Rn@,??DXa9KCjmFEl.V-z)n8h0%nien5_&
}KHRq6$$8o))D7=B5#=/_q|]#6;oBHAx{^SxV@S1^NQ?t$CFf5u2!XegOC%@z16,/sY%sKmI7[BOXxP?mIDdt[MJ
Jv#:JTi{[nLCJ8!.NGvy:j"A`UKCr{bCpyW]0E]X
{ZVXP$7I3!n*X<<MllwJU?&g57NmE@W5O/wkaApA6MG6DvJ6T5CB,_uP"j8W7My`K]H0
IWj/t`E#HjEGJ1M3-e/p)"n,e,){7XGmQ:Av`R/5k!*;rN1cCyGG-ql#ua:vtp:QB{,Z/3Z-qRZ0,J=V:Fs+Tn#^y|h#*yCT3<7@m1`YfcpwL}S
U^6VBwPc[KfnlQ!|wRNJe
/vL1w~+r"joCn6Z5MP+)T$6iUiE|Hx_Jj`kE6-DCEv_jki$hyU1_heS4>do#j#w6X^mm:le64S%M1q-u<mP44j3nC:*[fi7K@Bdd]VC"!?cE5P1rTf-!y"[qe8"&F+T^]0n5/,,$lMNQ==WpDC,NnF<2#3@y*U%|jvHWGY15![ZCgHP:e<c@j8WMy5]Yc/d$p<SJ(GM%b5l%TYGgdhJh&_x&^j,<lJwH`{OTouM17P"8EZnyMr!bcd8N?2Ce"o"bhjD{rG_&A4
etBiAP_GAJ&HUGgeIr/e<WOWO43y_[*AIsn!;:]8ER276`BXy4C!axaSN-e1[$us`Q;.E05ryD;`4-rb:L}j~oxz)%w)+^c3G^pt8>>]j#fNfi+IgKH*nD7op
"r~-Kd.2%FYb:f<j!"|LW#c*|/aaNxc)Z03]uJRt7#3TxY_*z9Ls<0Tb]d=)wy,:ww6gyqbG8&1YKY=Qz,.^^-2=>^Q8kAb&rdkrZplK+q9C|22r.SKepAKa_w-8RI{LcY*/%LV4B5N#oA]C(:6?"Z+Flvn-nt]i+Sl>.a,e}3#OE[>X*d?:S-uLMhzv_`-[MRm(eNqQ40N<[@rPkPADzFCh9M>xbOP5n=B!:uC!s[VUw<k[^f[b:"Y%Ctj?Jq+$Ed!K3yAH3+:yhmLYW".94!No8CEwe
8B}w<rEa<.|duYfP1a=)vSReg`eCg/9#c?Z!3>i(i=nQ-Q&&vtfLkfESdXZWZt.!n5I[uS7DXT5KAMBy.I]c3QB(p
T0QF[1`A8u3n@y{GLf:[$?S9`od
@HgN-z"22)`H&oCfC=cHUqHBg=n_oGn5)l&$)D>BG$):j;UR.2r5Z"ol`ga48u?GL)<t0m_``D!@uy0UOBI<*"6q(HCNv(^#qqu;bixSs,kj<VEqHPDl59D8/Pm!}:V90Q&I%&%DTikw]snwT8$Hv1nP6CydHK~n>3_:f`!Z-U#u^DQ9zHx(,JBws""#1_</(`e8!rV;VdDrF8CqqTVk@_y`*jhdh@=!cN&sw5)@vxAd81Sjn;A<T-Tx"dYs`?V+
Mtq-!rP>dN$C@5[]1{
-8(aG-2&ZvLgV`2;cugvfB@9zIjlE(BQ,/MPu=AXk[*0IycoJI05lT(WD<J?~rSpTMVC~8?UqaLqwlny):[c!JQ376<gNxOpkhEF2eb*I;-e32siTK"kW#)O`j(mWoiiDE%O]8aZz>VE_UWL`/+C1uir,L[sYT*q/((_loqH40p9APvL>i}F
Auh$ARb/Zy#?8dkTxtoMpGg/VRW;(%(fRDcO%Y4$>eF!sDv/*.:STI#pl{#_9eSW;P`.7:+omS%`w/38BgDjo-Wqnr5nM"+io-K}H3"Sq6O&TZ-_*hDmZ!=}MG%>C_9E.mrJArS[Ug<;D1.Zn0Tx4+Nh^Ve6,sOFWYf7F.Ia&2[,:;;)Tr/wQ;ci`GixG~[6cgQk?5(XwHGwWeeOS!QlY.>ZLI?a:$TWlr=gZ[gGKY7oR,bTu4T]_f2bpmJ:wFsmRG^0q]uC73E?k-H}-7j;3w=L_gu<,p;]3&u`gy0"7f2`f9lxB<P)2e<BCg@w8>VlK+$9VBn3?(1vmNvrs~dEk%w28d@i<!3kWOREr<*[,xg-/YCS>d/dU44Xv?o.:gm[5k6ld%s]Gg)pym?F,ie,XE1{wB]mbuYDi<;zCF1-eDEnKG^:(BxRu_lprvt>5q>_^)W{1[mLf9UqKi`ZWib`gy-Ew0GT<}te/<gZ-RkuB8@fPGEKw?lANpD.LU2(r*tz1m%phqo&=lbKDhDq
Zp7:xj:[j8dtA(.[LuK
2BTQl<-bs.4?Ew1[1u&,{1FR(QpEn(:rSF;=v-i5(@eQ?[GAQ1Ge~>s7G%PdA7eO|5NFA"Lyw.GCR[r+K#A+ujae1IWGfSgpJCHeY#W>Cdq
p]/[FEP
~e-P:prQH[8/a&GUT]$)ZZ+?ox$=PmO2GwBp*dZG#0i0#7hYf.!3aPh(bTW>o*
2-gHRSFJB(A$L/]Mo<R,$W,qfinMLqeVE#B`#0pCd%:4xbDcW(u7Rm7ooOshi@),g`^kK3CpL+mfU?B,*U&@0xfK-Llj:<J$%<]!M{B~<D&X8IJ4G.[}O[3i[2"``HG(SfC&ODJ"?Mq1qilP6m!XkP`7Yu>@&Gj-L6-)c!VV?~"so/q}&y8ph^x5[/_UNXO#lChZ8QQk_}"~]EEL_3Wi=0v}#$q2JqXsY)*EphQY(Rm0i8FEW<3L"JFF7j`6Bupi<_tzMWY?6.D}[P$;*ojOHIS;ICiEOSKz1OUY
ZiIOv?-<5A`86q~<.
e;=]K^Fm45`_:65Oej-P#Bz<iI=uky$RfSzyFgK[/QYqPK9ReIL$[BGitKY[U_@6}h6NzbL
,ysJ`;Paz*_,Zr,i-wz8`0MvvDt/`e$-BReCp_pOg"FNSVv0`Z%N.x-2_Dd%-rwx,Kd%m$1y}A.kUw{wrr?wnNqn<*
6p_5k-6mmN3bo6;}(~;$n]FO7owrO9q>xp,3pNcqm%#L:#Cio3-A7fk3xQ0v,nezeH_.NH0?<(DWA((,k6;ZrRCu@Ir4uB%j;#&qJr[~8M0l^S2WLQV~*;cQA.vbt})0.Lg
rUed#TLsPRgJN&hnl>UakpuGs)9phY(w<HW$qLi+iVSxr
k2N9>X+P0m6(OLQke|eCDH:Dhu+&%m=%s[,;Aa]ZGQ0/g:F**!>BJr[FO/r{fM6W]zE$rBF-SIKq2cO0Q5xIf;1QNOEGV}o-';
		case "fi": return '#X/;:bT+^/$2%ZX#eJsf_"YRU@l4@3RH~ZGcJaJ"leMDrDhTA3578r*H@x@B&&jhGhCCj$-.mH[+.OtDQY|&/u*BH!ByERg6RM*G$Ld,/2d]aYeVeSF-hES>o<rI6XIq-wr#DB]x#?sEcicyYb}LRsqHeGjuG^#_"tYO~5k3[s
w4@kUJ1H.YE9Gx!#!#&<8}KVhSMA)dV4#DhfURxs`yKsHza>w8mbyDr4=E#{#>;Nx$&x%+ceLNfQC}+xy~#o%4Cp7;"PoM5uf[=(HX(l9,kfi(_}&:C5>&]_JPIGIC)&jzsBH2Q@NVx/g%8_M$O]t7dPdk
W;H]Qb{fTpzxW?58rI1Vp@
Vy6v$XiX1-<5*[_PRnVMM,gaHVAfRf)`^
MGBmW$:bSd98J8]<iGMd;@b[?32c]B]cF.Wk0N20M.&<bsT.yjZ]Ep-I!>"!gn5LSewH34O/H
YmK|H86!^fb"7Le_M*)dT6[Sx^V|c5$lPII}FO^Q72vX#[k6Lwbys62+I%-;](8|bh9VVR!1i7uX=F28R8:qCtu7[*jA0L`e(jq>]zIbMdlDLs"bIm/a^1)W)~j[0IoTcbh2RhP_JGIc&v0Lp{H4n%OZ3%r3)-:N7`"J(/O-R9l#vNwg1wN}-=JFP?pO3S7y>jYJA[AN.1s&Z:m?^[b7*RtE3=>>"
G+DSq.o^<-s`Jl#JjHQK5O4&!Mw5>}B(1B1`dBD9X:>xPH%b^$kjNV9Z?a(^ZY=(GypTp
7k69g*@%sr]`qG6caHd#*fdIf=6}CZP}=[hW]%KYsjAdwmRA]RFv+iBHCuW|Qk2+oaM@F(&RG-3]D=Jj,:0<E$"21r]E&B&;&cjyq,&CXPZ!3(1OSB&qSAWKC#C<pB=w9#)phHouI%]df+4_(360(Q.W
C8}I0(Rj#eA5{BKJ/::owGqK-dd*:?$J(teLq6~.iw-2K&@xarciwv=HU^B$%/48]NFg+=Rvp+k2o0geAv[bt[CDLC"SB_YZ;rT*.bGdx4pv`sDF25>208wn
gi?6w=hQ%%TIM!yD+DT^OJ[ODQF&K+=>)foO?fX(V*v
aRdLZuCehflB$YEcKPp[7,O-"M)Gbh3@,L,Ew07Yjw*XWUqb31"s",@#bd7))#_?i}n|8{&[,a#yeT=3O]"xDGdbd(Gd@
W=Rg/MS<v!Jbg.T;%?Af6r1I5NZ;_qLqA?P;t0+Mj5_#x}M%lI;(nfJv({F0%VvJn47eLZNReh
b*Rctmf@dt,;r"~^M-Ai!3Q$2$UI6-@/IX:jG&dT}dQdZ0*A"eO3GBVHH*$-qu,d9+^%g(o+%wg?<.X4:NEWF#9PNn"ZW.#M
g2"TwR#E`N*[HOY7C%bN5I)l"3+"UCaM5x3<hC<i8($Zmj[s`!d]d0obk^Vlk>$eit[ERrC*
4^uFE#QRA#`&b_o2Z4Xv>CJURK[<5YWukNzy[w?o,/^?HV34>;$C2k%]TheI:w;Odx&Ynw@=bf-7FNJb:/9Ij!Ie`;)^/m{<!KN)]&jm93OD"Ar2.+}@wq2l=]%P?YN(%+%k%T&hbxT`V>Z?UG,OPx[
wK]_3C1m7O.;SGNH%p:OaBhE-y[v=.#r/qcNeN2p+lm_X$y?AF1tA<8>AsGQ^NzG.wZ]*#C(dXc2d&z:",[KHVNwRE)i9_>P/d7m4pu
b]%kR<jEa:S3D9h%4chZ29?oW-W
@ZK8))8Do43=eMH,1OoXg:]f
OkLh/t^F2s<NK0[x;d"8,lQ^
b8hD@,!IS"0*:Mtb>%nidWI%xVQ6O8)G!i9qNve`)vj><n3_7"{t^C(<@+0",v32y:jS%^-9+A=8[EyPClr.Eg8Ey^:*^#9PBrIdzFKPF7e*W"!<5p<F:ad/Q"OsVFBKAy;S[^
[WlJSDd4Gc27gA_(qgxuKm8sdF*@U4=hA"gYk8
j);`"Q-Af00+d7nH^kCnUurLHVFZ>,Q`^joQB)mifFEm2tB)Qh-(rv=iKSp0nMv![m)_Ab-vaeO7hlCP{V
VH@G$"#Ww/Fwr5F14OJpjj4J"O<645A8tq$:8tB.eHYC=J?;@u5&.^N:Se9,t#O-+L+^vw)>WSm.;/9WCcy144;{q73RWFp;
]Z"<Px,=%WfqK_Jn1Z%oRywZqYwT&`(-s!*t:BG58oO5#NRQPN_Qa^-a>R=n,rSX]v0?/<B8J
Cf02
aKuz<$PLShSA*@Jf>3,~#2_EAHne#KgjD$(U-O^4R;=ZrQh4q>o5x](IgI,"AM=e3pDu<Fu7;
Q<Xp,(En;:-DHNe:R;M`[!(jS:+(%)g+Iq"XP&2;CwTY?~&!
bs{1%Z.V
Aw
Z$~
A<}&+;`U}ZVLC:3@Es}W2mYE5;_f,CE1)RuV:SC63r?n[J3u;Y7m[MjPe#eoU64HEWwC4J|-Tik:AZuluG,:#UoMSZwP]DwOvBMq^!I9IUO=PR<d89(khe%ozC(6+FMXcZ,kO.h&hlIbu1{*?9|BHK[N&[RM_*ZpBU/08g
5g<4Y=*^]X1n8q&(v_
b^3/(GS0Kg<@7@$]Zs1Q9Dz^,P~Id?yVE9trq5Un$vt!ojJ<pO6(!`zl3EcJF+no
AwlbkoH|0W1]Qi@C4yDuYoE$3ae1;gL3F[(r_}=z!QWVS/,pV_10Y2LPABf2#AVKhFssr1FRI$loU}w@?:s/XK?iU%5GhN"|Ny1*heL%tBhlYr7#uVHy^Awpq6^v,=pAm<<~Bu5lKt+?!b@=E}!Ag?FwdgUKByvMlooog>]vkQ?Mk[Qoe8xoQ+l8a!qOhH4}O@C;yPFA(SizQqY0&uDfSi
jPu!.q!"^Ujp,qBKStC%6Ck@*>gC<o"-L>>.ynjL/5T<;TfJkN{Fm]N^KVY`9b@exm-SWoGgyy5vlfhhyO*`N#kD.
13Tub
dbGH%/JwZi?m2H=W?usI*qdUN@=cFkessB0nY&csK*-;Ku(U_rz72/W$.jR,<A#0+hYFbvp-M=RZ);6__iS4;^&eZ`dh>KD!B8V7f%$Js[MwZ=^Eu1{tS?SI+EUc:r8I.MyQEiu8T(HsB_b!v)z"|s]9+baY3XxYkI>%D1@HM=%ZNA_I:wT$jLYXu,mlY2&u"l_
jE4`&e,-?wREHD
e>=:j{rZE5I-dZ!-tO-1:xc8V$1#y**XVgfvqX5.8bBEFnZr=DY~s+5:g=$LM(o_ta$/oo_}LNK7?^3?94(ZFR?)@}E*F9gi4.&(#R&TiFB~&y(+v$y6gl0LHt%hZ#42P-g~*"_tCLtfp&#1As([3?./T^bxv-<3fzWDj.ILebtBsVWF/6/1pi7lY}9F:h';
		case "sv": return '!Zu;:g~Z+$"5$iY]EX=)@TD[IZ&S8TU`0VTB
R28r!T&y"%-8K(.WBf#_:TscN)J,TtV5b.o9%S?,Vg*CunuvxBK!Klmo!6d*XF0!FA,pk;
qy$fkE3G?"9$@x^EiBUd(=V.AFL6d0`d~whiT3LwP_L@!!&=KL+XN%BQ*"v9+KA`1YwQ<+<P-"P,4*$S^HoJ}4XR{4L_S4(,D"Kktg9@k_Nn}y~kkB5$`,$ABXrwG&EsVmJfAW+%6+8GzwkWUuRl&iu[NvHh<8e"//?L9somR0>?W+pv+.q>Te!WIDfS[7b8ICn*J!%+
d8O7mH+z1m9aiuuc^Ve#0XYGG)h"PPp>[dU,v#["N+TJ
QsjC1Q4c`-<x:L
QzSP4yMb$hja4l3rfN2<=A$8vYn|kykr]l7>EJnP0qU~,3eoXU/RSpQzwa6CudUV
M?3cZh6+[r)GPL}^W#w$zA["M%]xdU1V<u71aO[aalZDL;WU>6<`Q0pqw`R163]xC
(6Ms%@n%ZO]$e
s?uO:dWcI8H@)8EB{Ph9@:H[>qxS$w}=o7b?40:l_r"_zC-h{#ID
$!xM"0IZC~DdptUq8eXn#_yoB?-08dE.3{-TewXB+0@#@xhx(}-[r7(S->O(!YK5k;=V
+,ATgv%6GIf8s?(>1@>`_>t/O_AP9!gI*hS$Z.Fe5I4&w:YT,=E%}y!YZ][[X#AG4D0("-@y79z)h]NON
.@YR[,wkKt)XF6i*:H@j

S3VV]g
4?@$xeFS]bRg=MM,PAF.w1[S"^CGv~*,vU?cidv6T#Y!L"S1#]W]A1=;C`%$%9+OZNSjoB4,p(@}@3wSBu&+W8Dpb9]e/D-F+;-~EcZ?w"gc(+$oWg
Ko(uHh8kTtD2Ql]_km@aU2P_m($2ACQVq6DecT*@|86(Cn/<5wk1ZPS];ep*c1!7M]K!dIOUyeZ=Z.ur<(1?#_yV".oOYV+&Hj
KMU%Xf"jvW6zOcbcWN%@ShougrobhHShg?8Brf%7ZS&^NZ2TMWx[Ib[F)QOG0l3efxO0a*L>llG2
<6O$^<8V5<rnN;~"X
Gt,)qf2x7(S#yZb_T#
l+cunZ0,9#d2L-/[dpB%a:8|.:@;*xv:IcF?,OqDjyT(Vtse^9kd/}:b.yP
9Pp}N$q/7!2<p05vbA$P?(>3LSMAy>Kh*[4ns%Z)WV&JaT`1<NlW)(SWCP/1yg/%(lk55KYIK;s}]$lC2K:rnv"kCTY(cKa<@(d!v]]E5tB}-1-W!Htr!orVA^XH$G6f@/][c{WFAOd}eH_y$&T:5=+{(No6rJ;%MyPtcF&4.zSM)=ZQdEV`48;DWs2hO/-(s,N&SKr4I55H=T!W[k^[x/=&x#oWnj`]U|IR1m2JixB~YUFF.P/RhE>IxVRhdeVURbew^(Oo3@EoElMRZf$[E%);tmAi<4Zh8m`*NAx^RBd+>!=e2BI!@/N.#tX3"SA&fP:nOzr;-z"OJ$yWN.+1(4-NKM,*d<hEIkRV.?.87R(8<@Y)vo5ORK6OHlQLT#%k)JCrLQ1[;`n"$Yx:yyE3C;:zH0Vo#R.:9:&]QhOLynDk)]DMg@8Yt:xf+4Fy"(WrEv:-Zgnp>n+sa8b]AfaC]qY~F"7q%a9qA5ZluRWd(+CSI#AI<
!R;"K_quE{Ou
PuPCIC^frf!1/_2O@M]-3+J"?OUsJn=^LI6yLP?1rm`JygOvLG8m^ITc
Lzj:N>49]1Pwx`*+9"q|eIF{*^W9eY/K"YSuww:Q!<.&=Mvx_oNW9X$:Tg0f9#ICtyZMxhU),WRB@AhUC:0Ff?M`Fa^>75=RIPlPs#wO
b;HVW^wQA/i.&<hE?P}bi^oBTOhI].8egj9nAZ5^|orQl=G>
Y!3>.$VIb!Y:74usG@Ssywc4[Igqts=SPH:H@FbsUiiB<(L]</Gh2*F+[3C4tdC(?gh1?1p*.h3k?4^
SBJh6|tasv@B=kXRFNA7VQmKPYEFCBFyK
tq6@Dh7?Gq)V?J5=G;<=#P
[*VmS"8aDO6oiokoPRcOjMw*).w;(A@)~=@`0Q712[c[D.n`N)ANja-"J45?M,BI#d_^o_~!Ju0TZVOW7bn/kUB>!ut@>@Ory-E$l
nsE(
uUP}^M@q
mS$sB7$:a7YDJRrB16B*b=vai(@O+F`sz7pp^yOqIN:G=17k.3%iFi*fbTcFAF8i^gpD-G?*#oH4>LV02_i6%sYMvTpmI%|"mGgOZm0j[O!5sDV=4yS6}.AyZ2K*l_~q?u<m2?)vmC2V.Bd"Mog8noI/>E{BwRE`
mZL;s
Al))DlIW*<TC2/PhLk8w$BWb$X9`lmg8tDo@,B?w@b<"ZbMMstp,FJ6+Rn$3a`EWw1xv,Fe>yCMj[Ks&-+"o[?1W@
X4i;xqONu+@yq?V"%=4NN/67Mi*u1JZo)xZ|`#:,OMN>G4&%]w5uH[nfuS_/XT[t]7hb2*tGVFl-SO9o,a3;w4CC)zLMR(MxpjQQ1MK&*d`ic_s)f+
mwn7]"l![5G=)>4j+&tBZ`s0MD&HGgq@d<2Gt>3N<qq
N1,#Pb-ogB)k*D,pAe(m*#@Anj!6{-_7^M^p9n?t2II-QmIMT>5KLfjqCTgkA=9H{,rhOIkLy=A*3yf4w5>z!3/i65U`OS4.>-Nm}ikcBCq["3FW4I{72476eOP,}3P`jj-4lgRl)?EUb7XE)_Ewd9kTQSBK+/V
DtMDrwuA[/=NZ%,d9bx1t/z5tj?^I4I?k$6jNCO`)OA=-t,lyctgFj[Vs!s!{mGvBN/V&ej/!8<@*:lpYFOGB4/S}34"<Em2](21X-i2U-,ezdH.jg&*GP
h|kxO`S4oHs^pP2dtpm)yf>vbTH3e.Oz278ilgn3KDdY.eGK]=vw7mE_K4aGLFIt$ocHOM/$g?8Wo/ZQ$(FMEjMkkDZ8,`NLeN8wcBta9uajM+F>aA/Ka$
fyRCIkk8J1];30urbA70JA(9r$A?>;y_A7;/77a';
		case "vi": return ',X/;B]A.W1*^ArU1vC5J;V9mgLNdk1EF&5,MbCz+JlJ
9:_;W[~td7bV^e{*kP-W9Ge7X0gErQz)s<l*I/(Pk
_ve^xZ/E8GGCT_^9z__?&Rcp$aXB[uf*+U=rIR0yN)7@{Qa3f^y<,HZEmP7W@.eCyhMv;;J+44Gu9aTS4!Iy]H29YyFKG9F)TiNvt1@w&uTb{+fediHAzeK4o7E^AT2LlPMNfpyw_<h7T10lMVuWGt[R,
AuGo#m@F)=~]dy2yk18R<2N
,F(y.2tn{+GU&^P`8]X49t:94gd`m?(`Db$BFqL_R_x).NY@ng$y-%r
)G}J@I2[uh4NAxu3fA2q~_,7jDUHNr/;vN+sqvt,DXJO^GB-COY&fm30B^2Hgr"G]0(8ilgj9k+uD(HEevUD;eQ20MfC;EL%;^^sLr6vST-U|r/_,j9E]1jhp?/ytHNB-54?NMf-zmT+P3vCsF8uv
fROHSRIy}RlAlw@ZU7fv95,9?/x7d^7GXQ**xyqwbyx,ZR+:q@X?|?CtAg/H9J$1BtY241hP3@Ka<Fuj*80[s+aa!ngDW#Q!Zr$XHD?oenK_nTM^%y*+{WI^5
|;XD}L;x#SK(1^[]Evwe!,q@6Xwe4XGgrMSDF),,Vj&X]B+Y&Ski5+xrjIowWmHgLfvUO+gLG"v.B%ipnYx(7VREM)9r7q?onM2P<<`iKMACwWt"fk/J
FTC|lMs&h%8`$d#uAQm2YC<<HEn.`%v)aUqSCkeIP$:?1NkCnEfWZjgHFaxsj
`T<2=~Z(7DY]
D1},1eWYoA.e]mK
:#z<YGFcUDJCiO.Od=uJ6V(G-ei?/*2({[`QIQFVz[UpD.3
RR^^s9b5Bj*iNV{d(h=4JLyF=&aU5nZJ6LJ9W^G`8C"dyqd5L+Neg
iG?S#@R262jNJn`oAcX@b84QrE"[S(FmTX^]%qbU*r@Q2ff0$"<>SxydlvnH2[`?iD,F8j%Btc]Px2k*wfaxqozSCmQmJA<n=^WS)QqQ7k_G.EQR;iX^@+Q;nBBnr(mr%<_Q"2Pu{0)DyS=;%!2]W@#sl%Ro0E#Dp(s<V]x=wpk<l=J#ECqiP()oM6i(jOm!Z/~=}a@f{biGo
Y#5Y
g]1*,r]Rti.4&PGoM^W?hv8&,mDGIVT0O`;EMb
dcTje)uODM_$hvN@&97,6atuH;g7x&g#92.p5+8h6/U(69D:(<f0mi~ydT1y_;8RWPbSo:yngn|k83@TVp
E2NIB?!A^nDkTXy.*"[Lo)o1m}(Pk2"fH@H4DT_rVL!N)Vy3"hA$P3rpTcTYRxGgr7P-9N4F"X$:K;cNV$r"m3TpAPE9n#k>7%VB<)iD.Fr!y^H9<4B,PoIS1e[mc5fasB24KG019MLcE3fSJ];#ivOeyNHo$Z125T=I]YXX$JqpQU(7sy/:Ybn3OCZFR^;XEM]2q$:jxS5"OFOy#l37mURX4STURy<<h"g%[vg/*l!tXM8Pte(kjbSU`[IPb#]0AIMbsQAdudrhVHtxs7!oP{GiY:G7[(rlpH?q7jFFLresj&xJI#]E-8I`c=nIkB?K&R>Ez)
zw-4q.R816r2U4.ymyN7s
Ktu#qHk9_<M1G`oeJWS
Y7aJ941C>lu.4l6-jBvPyb/r|in-^;sZ]"/OXrYv=/{!An-+i"C(KII##p>;PGCq/.}),Xn[6f<UDC1,nU<IdMlTL#O+<J+:nVU+=+$xs&M(qT?<^5M-]L)s<KU?qQomeb=F!-D=;GXiF2&V%o&W"p#RfA8cLlz@P#uGs%53,Df.V;X(DA:1@*7.D1V_+&t%u7eJzr=jY;Q2;U%B#>5@"Kg9H*88&Z7.h"n)EY[d~bNbMxr.~QCIK.n@Mb25{vhth8z3[E[*p4`gymDY(R%L^j7/zTCYv.acGDdxs)jhbt6-DIUs$B|"~s"6sEeWT6NI1s$wkW"2vJHA~ZRphCh&}Y,6gG4/2L.FeZ|PvcOZDO[9Cn;Oz?$x+Ynos
n^+X@.BGl)XZb:*R!BJB68UTAg.^ZsN"L>T,x.zgbe6.l>6y`C
O]U6%LY!4}WX$"MK./$VQ.?(h!e4[yt-1{,e<4Ru#9A6F/YW[1nNeFc+>6,u/yQ!]LPz;lMIWR81KN
yiOb@&5!9JvQ.r*I}Yv#_HoV_hn9.5[pOFR/Ucswu]BC:Y
-c!CE|Ufp%GV
v:xi[L=Bb-4:jp*lEmi+lbm3)`*"olPWXeA-*p~!N8~I0Fe<g_>rce{>i"Gt>T#?-:xx|r}`njca!%u01"Sj3&%#8N7m`=ynh>F>(R;*=#H.Oa|dT4N@hb&C@:cEkIrIOowf.7]9ptr&D
"tJh2<=vJ>J0d
Pb=BMVK$NDG^rv?$(<9Pt
=m}-}IRe#ACi0_$b:uEBDn@.TsHr:d0PJKrUcj5=hombEc>=[y)V_m@QaaM.RBm<wt|z#Q)5DIprP4X0()HB2InwQ&-7JG!UEh@ST7t+^H<Iyoq-.=js:t
+yLdIQd&$mYj1+kV])l1f:-`>V-QY+b_Pu_cAH
}<}WJ9Wy@"^OKjOWhR8/2;ytI:=D3tQj:k*6H"#FCbAAwd[y#5;59ObJQjU-m+xerqq:wMu@X@Ty$T&U)T,uo-v4SdXTgBJvy0-+aL><Lp}%+h&W`IyxvirQ?^=N!!Ff@V>50+bEk#x2c"/S"6
/|/#
iGIXxnn$^bSZ$%BJ#WbO50Y8?
otfP3HB!c_!0$ihKI>{oYQl"5F)K5/u6;Arsb*0o4Jh&rj18ax/K(//t.GSuUDGeR2<IkWb%@;fb*)/n,?P#RJHkXEvQ5iDO}/e,7&Ee1Ct;A4MsIs7l;,XU|eBnUd$Qv&"E"0li2iQA<YX`0(4VhtM_6Kai5?WUJ`[6sFINmvPAZ9D
^%&ad2&`vyR
tfno-erA."Onrb,4opa3.6^gu>
B~bRPz
@WWE:XXa@Qc
"WxK
+1hz9),^WQ=7#q!9E
g}*548wV7;6Z@sG1tGMRL^
[y.HnRDT0n0i23FH[ochnA[kc6Ca*3_s!5`L{4mnN!yQ}18sg(I&Kh0Asi3`;FF%0I@pkx1g
bB:sS]h_[V>Miz#v
R%xuI3@"B2Gy<pd60LH>5r=+8</BEHoakkWrUgHu*=ZlR<=
GX84-YLv&CvI9@KfxXh>tI##B<9H.
"2-^h"DF5MA,vl8WjjwVXo_=yAi-xJ1e3?wy?r4sDZnN:M?
RjUB^R%IH^{
>jUiz:"3}pGV),?+W]&Z0U%^C
WMad>qc/~>E
5E//%8@K.WL@hk
ORn@d:.u
Gg4;+51In82(-b16z*9ho0y!w<![dyl.{3qu=(Jg.s_q`dFKVCMbz6.yLVhP&y`/p.mJ.Sx_8+J!7Ux5b?X>Ae]bV!=hXjC&&nzcP#YdXa/Or[ouz>_#LUMN-yHo)';
		case "tr": return '(UF@iaMD9?T=Br&$@PmYg&@GGBE""gaU[*;eL/i@v`>2DAtxlMI,!wAy[?f>a@r,UsAngL|uxt-i:%ngrG(@&s*Fulxw<Qyu2-BnkfitsO0rj@92rI17Fh7iM(r!X",u^t%TUFj+f.
h*w^J
GPJbw8F=R"a%Bzw7vQ]A(th[B:J0;<cefl]xAn6]U{Z&)AZw4VtuX88.`kLyF)k[CJTDlbsr;(N{]|Djk}a(#8=7"xg]qlJ<7vjUAaXidWKo`
V1)KX+wP$G-~%1jV],pI@OXewo#`Md`x,C[f#[ZSULIGC=gkT[2uK4uBX`=Awr+6>+b:U
2tpef/7qtKVw7PwUkt?5UPcp$D;0+`1:_9o{UQ24Ll6-!eN{q->m7cbE!c=Rdfec6C_cs@$FsIhMc:u%uU1{$yl[yP*006a{-`vN()Qge*W!@;O}aGkp(;i;Rzq,`qM#kD/cMUYbwgG8$.6[%Ji[]AbBd&E1,Vyg;B-x@d"Dgw
{xb5l%och$PCdGt?{_sOfWRrI`:!IQw;AOSa_z("Zy+_N%/O{#&97xeNml(ur78aKXE9$[CFTU5=G
PoZWoxs*4.]!FOF$S!z!<d=RRHB7]gkktlXn-!z=x)il
_k?l@2A<]dFj:P6^&ap*v(P5n>Ji&qH*nMQD%RE,t60;-^r@mP,0N8;]tUQgK:eFU"+Cxm8.C+NXD:yZK)C=-,c90zZexI2&#Y6)pZg^9A*PWc6A4aQ9J]:lsP=C9V_V&RQC@P0/%8W)jX+)0F@kA9F$pnH:LI`3Vu4n7dS0pO+IHL`X7hTWfgCXpClM3gy>4H#y(T3CQ<U-%-c(K"
@[XYv?u`f19:B_y1|(OsxMx:uU(nHS:eaysa)y0*vOPoI;/7%K_=8>fbU`IHuQ#:TR1U5jNel"t_Y@GS0(SaR,`E6EWkRd*>me}e{oiudOKGt&RtjD:73-sE>]QgAj1(fGCQt^pR78O:9R5,A^tWO<i9;1fHywR3WN-_2^6TZ#O3Fu|I.*-t~Lo3BZz8qc9^S<{tmOIl6*c[;5Clw1d]6-[`!R
t==kj(q3Q0Qk51idI+v"8/s{!Qqo)Y8~V~kdyaV9e&z)UxpmgNnM=ajvyqq_/^C}q.z(H3?@Uvd7w$exMx_?p_o>FIO^mmhnP>R75>Zgrt?Ya<!1wK@Qf]_<?30}mcSC1tH_:IDl=U2EJV5PVwRTcb=$X]%-YINGyA;=:BF~hAS9AsG#5B]4,|=6
2KlrJ330]EHDa^V%dH$
{T`K
_)@w$o<`>kIF-2G7S-$Nyg@.2e_!F[<!#.tbwQ
N+x/vrcln;yt2!k;"Oa!z
Bm-VYE5rhO2i8lNA|/?,I1l-jc=De
[!q("?!w&13DB=f;CiI0diK"jIW[]U7V$>F5goOb#d?Q5bv#}U@ct(Siyu&+-a0y0p=TypFrp#Zi,nR5$/+?ZVh/`vb
=aBM%@z]"TEE*1Z1.hcj[Q_#blo17k]$umL=4_,;O3u!kD-v1`]h:ur4+#M"Gf10CCeuDgRI8j&,~fx$8SU2OS|D
6o3|yIZZ7i)Jn/H]<GNdmf`
?,u)OYhSi>s+CZB35-=KZnF`/(cy@Zayi}1;6ti)wQA%<!d=$k^i"-,UOD"8Q
;rQt-hS{63kiIXZx"5t<-7;Ungp5.AL4:olD7k/EZPT/o-]ML.Di58Kn5;dGZrn$Secw<$EPjd<BC
NsN}?@TGO#"zis[p$4Wb6}+o&z<Nj/OFqRw{7t](!yI"_3WTl3`SN>8?JB6bvOr59H-/sE)aT)wltrbZ(WKIU<$
NJ
GP3Zk!"
sh~?~2NR0d*#|<d?coedL_>>"
qS{O}w"Z~)S/Udl$S$zw%8?!iASbT/=DAM6QTgi9(nW"D+bOf-j[=^<IQZqQd8v"4Um-TDkyI*fVy+(/wA_$*%*,ud0_@q_$7K7%~nFOrx~j@kP[l<rtnX77w@>1iHg)c=zz(-t0iu97NIaI:%opqPet,SAZsjW/qpnU3xn^]N).`qI%gQ*ojr">7NOa[y7Bd/tO}ly(7kMRjD#1h,nPqGWcJEl1Q]aXt>|X|EYPngx.`mJ
(l:%P8xT;5Py7Q
QkyX[cIIg}e[(*@U/!BpW)>zjk*%fUtE;n@y/j#W_qZTdI_H0X[<vEXv:#C9AST@<Rj/BPy3Fa;Gg.HdS`P/v,tEl@AA`@.6`t4LEHgnD/epK:jJk<d
mrD(Gk6Xgt-(xz#_-V2vgufbL;<M3+ev$B[xMVk=!9Z.Y(@jo+VC7}abxl4bQmLt3td6I5dq,!+VJNXPBQ-/+ABrQBlYFYW?hFc/V%`q>OPB<)VjaX)usf!jXDjT6
h.9@wH(a`;o.wL6xkiEz
}xEPVCXL{7<Cy)-yj);SSBPixU!"C_fu^vz.z0_=Z8^8b/Cr:m!H0U5J
4lRHZ.lDt3:j$LBr^sf{o[Un$Db[S.(zwJ*r^,4|o1t^[n*w!@^y.v/`#89P3$O]7ydq)%ZAZ&mU"8)0Y2Qn?{Ax5Vo)SaR}^|R|IWyj6nRso7d$^LN$[B^&hs+u,y)!cDJXo1g/`yTX(l)`&Dg)9Cmimd@H8}GWo;8Z"+sZ-s8)YjlOEK8w599X)fCzs^W[`;
N23^i/cL/W&u%bt>]C0:18u0[l<GQ7pRYrFm?gQq3+^v[)5P^x9D`]EWYOE.*O^e3ZBWWf}(9)Xi^Q}k_C+;%b,%x@J%/>M.P!Mk&,&WfO&oS]I8e_(i[
4YD/^5F<M3CJ-F]=:O-kQ(~i9W_[m</1uF,)tKdO=s42di;g&^$=+T&g1<]])lMnIxzD!v"H5x$WMd#P42YagBQI;1g#~m<[^y}C-gv%%DcoQF.?!^y8KW,FZLi8bhbuIORtT/)J^lG`Av0%Ff38V6+p&8.tzj?U(6qPCf.QCh9PHF7.8%tv
P0!I9,+1uJ#Pq51/:,CvU,x=s0s>a|Cmdw*rTh3D9Nfz_3>)Kiy
F*-`5CS&1g*Hy:;1V<cGhHTGX^i*;6Cnra_D(dl9kKd+f:N.cXRJ(r?FK{TL@tk3p?G=@
/L%Vs&FA[n>NRp6ra|u
1pm9:TEp-SQ
ZTYq8wqxZ}prF@-YEz;ky!k1FKc>6r28N^W;a%&Dx:z(>4lZ#-;1FD[}L]=+m8m)N|?4!`xkW2(rB!_KOr`U..scZdafXE9``
Csao*Wo,mX.tLV#g^Mt1dVo*^]eId/v%sZ#
Ppt(gAI@LCQp&[(.9v(6M2qM/*[._U.i6=u4x1h_I0VM,aayM["v"
?#K*EaeK2x0;xA=>asiqL9m_+$U`Jj2u+:2.#)&TA5=GMC';
		case "bg": return '!ev;BbSpM?VH!S^"%hLdj8:(l^WIKR#$1XR4tBs`9aEn#2(mPEOgw+(-k`6Tm#q>Mfw7LL[^EmGT*D`&`^{4c
zyFuUqJvqJkh]RHKcH&nWyt[InLjzc{Z0oD:6jdYvgy;gL"BoJhP>l=]ZkW2[vpk7^F_RaeYx`1O~6~n6)}X.l>^RwW#U0eje_m@+Wi+(^3B.;)@#%7dvv;jk5Xr1sareQe#/8yJ.2w,7y#=N6#/WO8tLl-4(s6H<AL/A2Vtd!Q"9uONKUQa@(L#s$O^6XLB>r!l+)WVy_lL/f}9:"hHfJLb1-2yz7ut$],N49bO<a-VH_L54)R3:U4cj(Tu<Fug
ejU*17wvuJ5*]dRp-w/*v?a0pMqva`_}Z*_)@$J=CLS_VKuSSWMlC_s,9lL^0-ja9PVhiD?h*]H_vggy0(!A!E:C)GxGnX@EwrH5P?8nC7Iewv]<ZR=32(]?3%;-.zeTax7FiW3ZN!Ar*%B2!r;[0IN*sK=.BO;:%M`A!RGU-cc9H0+h3D#vC[*jI</HfYpb(d9&m7LFMOLJ@
)IHvSGN`eD&[7cJrT3U]FfSv&.AYfV8sk^[2Fc`_LgqsQ{LvbfXb0r>1.,9lcoFg#c6{*PG>Hzeh`B:3EWD(Y8F|]G3zTwO"AMxN/OL$m>mkaZ^:yxb::WxfymkO!,
u]Ee0y,qV5DS
j~LW:IQpC,s3Nm$7c#IOKj04.Z3(89k@X)T,<-_Q7kRr%buF*XFd>)[a]XYAnW/E1c`[$3Zkdh-D0Y?HC4Qt%Vdeo-rEHz?rtm_"aAj]6L=K)h6T$`ZW<S57K2"X5!Z6Q8n0w-R.9~K;?RHTtqCp%NS[sFAusR^`B!<NIyn#VoiX+xTeke+bE)-/bs.*P[P/j<nt=fX+WhK4IAXk:RNd%mx|7ybw
<"+p$0"ygS{-n985OGgUGxl.B+1:zE.YNgG_L,:=$C0R,#;ka-+.La4N3mgyAlzT(gTClX()SX0:tZY!F;;Ycmk;w5kB|^of,/!R!`,??g"#SkR;x-F8X+i5p)-b9Qv#7!wZi)U%>O8C(*RDc%XC4IPmh<%TfCteTlWKH5DZyZy8?fM6,t5#?iRU5k^J[DZU6C1W>(gP*XytROq7@(qOzrqjP^s-|Y)F"qyVekZfF7,""Hjw#5/WVT
T+u3up3Fy]Ptd/H?tmAKfCPs2?Tqf1O,a]uE+.#k;:q9&oL?3`/-<mu/.`Wj[VSH4Lp9fzfr;>WKO0]zduyCS0#c,bTZNT92#9C98eF0mMDdg
Q`@]9JNR?`;f[^5I*}cy[5jZ5zf?.Fx2CH`>K-KjR/c"2AeV/0"WqQtm,88^@MqaI1h`B{=s>qYQ;vdV#h!~a{M]d~7*
q`fTs.b:5:M&N!RL9-vUCb#wSsMk0iMs[QC;=-F6L.
sXA"Wd6s>="G#_]{t8gJxm#n,{&3B[$Oox)4&`,P(<J/j88`F[,^iJTP9L!n2h3GD<_mGbac5lwG%0Y]vT)L+,.865a?rfpdl~36S_)=:u;sIXust9]0>*e7msaK5zD==XJ]iT0%3U*UwYtsDmTN?!,&@"?+Gx)9ZOqDVkwO.R9IfztP27jEP<DaYoV0@&046_.WXQ@;w@&J[xsT<?r3h3x4i!Xl*/5O7@bnnEj".6VkWVKI*H?F
Hj$4Ib`!>Uol%8V0&,?I
hEp5gksFfju>w/"?J<w#pAOU@[+oHJ2di86r(AC)UsLtJk5
8Xk"3S1I6qcDl(-(3_t&w:M0"lD(sd7ZseM~u8.7=0V:d:5UpXl=Y+bv(DPkZ%9;pZ&ko>TNYoZ6fSjzxMQQbuLpCW8#";py)WfnQ$Q:dr$5W[`0vbG&CD9Hfuo]RK(p2F<R=P.cA
DS@E+q+353,jDznByiFr-s?6uQxW@d.pu`0lM"dcoNVoG6wn]+7,EZ>aF;_9;H:w1*<b9njB87@h45M>"7L!]ZO-;dDmL1)cOme1&>B4/s>;mXY}NaXzUah:+1N;<^Fzmw
&$P2wMe:+8,C!v!]-x/qo5S>y9d3I-?aj]71
`5M3g.Q_fx_:0Esa[n&"`VAj*wTnQN`>MHnPtcH|<M?TKtq,=4+ZCBBQc+^h2#F.F.J4Tm?,?N1}aJ]#*!"I`0H&C{d;r]K<Obsp)05GCydQ$y*~GKQuR~;S/}wX2vJ"A)AJJUGn!}Wv1Pwy2>BE)m(,l#o*g&-zT8?|AT#z#78V9AMlB.@hF2.aA))b9}Oh<(0;q<qGDSt,%IUuy[Hw@0w&e@
0vY(sfocMe{1Wsp;yZAM,F*1--_W5w];wn&u&F
!t$)eqBDP8GU&OlNlyRkbG]@fy:8p!b=v)R$W_*zp5EsZ_oQx)p9T3NK?V]jI.jWOg=-xs4z2D&n?]QoyHH]A26Y0AfA>aTN>un?:UU!uo$s?,=&8JZwtlK(W?fZK.
Kp{ef,T-Aml,4kG7!<
9im"wb=t9$m1Fl:$/F4&`>q
XZE"&
t>-;n^F

Joxpke/n5*Z&oRpU1#2$i*6:.!?7{I:_?e)R/8hwUv06a;~MAfiush7D4UEf2!e<@,__1^75eko9@0fNje|`?K6"YA^vCuRG2q|Q-T;G}4%k-N[D-<v-.@^QwN}m2<L0HE(uZNdBVY6LA%,!5BXy1;GVdL~tzC6#0!7MV$mU`MK+<*2ddktO@(h/~wo6y_j#)a;u
;"d7ps8}?N;zO]NX]ZyA#MuhfSO{eUWq%31|iqHqCVp}O(&Z?jv/1_e)qi<wMmdHqw2xq|sg/dBy.erU9|c?51(`Ny26a!+3VFF7hRCb$a",gB!D;S*gl0iP+kmHJt.*V
+gdU7*K>5sp^H#YwjVa!
DO4/9Y;:
P_S}Q&Xxi$%:8eK<$qj^D!j2.sDyO&7G>6l>yb2X:OFQRdR5@n:8GU]L,No;/rt
9:rF>G%!rn(g.mXz@PN4N4YNlUrhA;9%lljes.VMP8i2-v^oA,a}w"VUG{.g<b"3v[hd+EwDZ/hjn<3
qQ1)]BF@H("@9M-CXk(qGavrVkFVm=RGT}qFmXN^;
jJN9MT.Zf7d6NnnqJxtf[{CfH[;kdr.|8[8vviwOH74YEfS]/%0ZgbTz=hIhLv"6-%Fk2)&yFGD*TONz2uOL8L`QR;E^hG^nNj-ekx@4pA6Ts6FX9x/W`>DB*=Y+CNe<AT[VqF?
vhkrS_I12LaI,X1Fwj;9JC5}i+:$ag1RFc/Diud]9e]et79A=EyW`chao:iqM]L#VY./xF=lL,QMA7d:+N4&TZ(%q{ljnRbJdI+JT)0i/:UqAS>=)}>*te;jeC>_Y~d2d"FpJpuP!zOQ8
a13(_rv5FZhw,gD7;(n.Jpf"4=EUOs2V`_]/D
Yn&c
9)69IE&EURG0urs:_&G,kLU;f5~Z2"%*FDW"VGCL(P#!t;VIcYg?_=/1;qS/39Z!P[`G1:0^AT$TqZ}D7MK*Xlfc&l9DieM3nV5<5@}h<blB-.:L#8AK>(0w_2*pX
mgk1uZ;TV2"Rk%-7=80d_;RsDqf?eZ~y*GV2.Ru)$&Lp2wA2L6u9f7~d9jY[lqyJ_2xqYl[%wbcUOv^w86khd&EaXn8`o]xu5:B9lsf04t1Sy7"@zkI08`TPuu^9wD4#u(rp0K:Ztc])8B%O6YOr}!"gl!K.=Wj9B<j&.q0MCKkCX-3+ZVy*"#b+L
FJUUmpJeQW?^JyXtBqsacQPe~2%%Of$+;;U%0W5W#T_t:y"`Q_Kqy%V1(g@viGwOO:#OZFcfGQhN$n@=EpK1n<rHJ`Qgu15p5e17V5!_hj@H(B]M@_wN16XB!`,ZDDqA0nkD+6b3c0~2KnBMly#%0f{J&boSpANYHW"
`WW422IGZtqM%
(+=7PoKm,grC+,@5HqlXmEFa.-_hob27#nA8u>I/hO$J[66VgVz-Pm4wg43m{>_2,po?+kysH[B70*Gv^!"r_km/=g8lwKU
D^Bg_45:q1ifJad@$:6E9=m;<BoJ2F}K:&)MwTI@zMoi2XdpDgJ[l#e';
		case "el": return '"h_Kjalp])R4omo&zs5N1._"X;GQTOh-2"~NTu_Fw9PT9V^731P)&9g*hi9l~2V
T>ZQ&h;h_wj?5rimYw>
?E4o;"R^fs?y
kG`:Kv!LD!HGw!3"
mcJmS(aaFmKEJcaiUB7D!Af,kse3^ByoAnA@RVIsg+ghpVWR/`#3=[j^}3A+x@Jk[Av%yq$KtmUjQ4emv_fanmjA]q$f3Jw>UkSm:b1GQxQZe6O@t3kr/RGbyPmho]h(:3B/cxJPcDOI=g@U1n:whGrsKCyg>$GIZxTVOm|4XM^gA.5A.Feoy(6e|C]4NRN;jecG[so,XMobZd%nIypDPodj(c%tCTZ1PkUs>ji&Zpor`NF$I=8%mbY2E$sGu*,f5b~#jCX79d1TSYPXN/Cy2n(]/_Y@$SFKO3mdYSY5IE%9Kc]v7#snO!!yB;6x"=%m>ag0J5K
<wEby-]n$Yacc"5M2J6wl0QVCAM:/[*V2c[AnCKgajssKVm(`c[hy!8ME.n+~69rLC^9,qgGHU>$O1PVwYnAJR2A@
#0FdcK-PjKeddW^2FA!0*B!$*[ip#8SV?
AxX=BdhZU+B-vg:ctqtSDr`B0&kmn<TLY..>T?`2$PR
M(3q
70rjr#lo4&B@>T]l3SmUGy#a)9%l>bZQ#}3"^o[tT
-g&ZAW])vG9(A`hdqk/{cAT<L>]1Pr2DciEG;}c%$.B!?k]sZltSg@&HHxOHEZ#Zi%cJ1?]+8?^+6PaidA<y5fq;(KU*cDTid9re:n"nGEX;P<);?3_z
V>tF(Cl;b9v0xOkh,XT6kIa>v3Z+M!cqE#:hfV-U+K2mccH%!**g<tC;X2-(pcB=r9G2!^
vm@AkGwU?j:4^fEGyg.i?AD#"Oey>N8&k_SX1T(`2DO/?,Wet}!ss7G&G%;y5pYR;^Z=.8CK&w"29b7=YYlB"S>xNH&F_7Pq4Wh=o(y^s;)RnngQ`)@!Q>Xrra,3*--7nz:wmS
QOo(e#PeT2b9IU-G{<f/.XK[g&=3daEZE[viXVNv&
mqdp`aeDa0Mo7d,_I(y!p1&]nFG)qs*Eufh`<qhNf<*->Antfv.Zw*6vD0Eb$$DwW]6<;`B;mFRd}nPf2^&>iQx!"^?.}!-WYuL+OUJZVnBu8!ykz@lAgKzbTHHYJ+5gaMehlX$trrH=Cd*n<Fy!hL}x-I(:T%q:~:Mlq@]nZPA"LkBj
15Oa]}_^$]jTEJg$8ODn-Uw.$A?Cx3t*L385D,w^rSQU00:%Xl_dl9P9]QdfO=Evg%a59F_p:~%Pn/H)?#.wG
O%8.D
tcM60-BuP>,?QS

EpN)_p"~WMY`?R!Qd3t`TJ#zGy+JW9$!F~0&Q?o>ldwRgB)wb5Om,0Zf/eRPboa>x#AXr+@lKsnH8O[5T*eD?WOxLOcCJz7`%C7xmm3CJfNu4/?[]o*(*8HM
eC[2OU$9Cf[_245JCVk?{:o8?g1,GOg[Jp3:E/"iD$L_,Ko,#Ap8|X51Hwa>fkuiU?%RZltI+MCh.^La7mkt|Fl9.u0l(##pBDsI*)TK*i}ANY%<RCR"sC/xY"XEy,s#YxU*I9=qVE{)OLDokRg2mC@%ZA{E8ltNls=<KTgRr&qo8gWx[=U!Ny/dhCmJpW)Wa.+Hn/L19pv40Ri21*o>ws.o+&7A!-!8M)rsfPO$E983{6Tc|sI!R"D6`-Ytkh0
mOJ]~f))t[0xA&Mi<$4/{XDI.;T7e]J1y+7cdI+<jd,>^nFi0?EqRe6Hoq.3jcKTtkkYQW:0j$lh~2t-75I#1fd4~`9S4lRROu4pRn}o8E?;281Aq/gf2k+FAo?fx^,>}96d!/gPO$G].H`1wLwOYk(,?y-H!d$Nq7,:}w>q
/|!nf5dXUK#.3YF`??]FM.t:9a7ZQD?4Sw
G9mtc:]"4$4:n&6M2MD]:>*O@8SKOf^6wd:<^g8eLw8B7,%lis{VOomZd7b0McNu;O8-FqzR{ZR-i=Wj$+8dS4sx(^Sw_v3%x){6p%@<Mu1:)N{:}JOGZy16j&mvU^O*[oe:>W-nVqU/r7QFX&C/bW[`My8VhSu<Wq6y2Xq-crN+F`r
Ke?]v@$B8&>s:0}UN0qmi=9I&Q#sn3k6$3x(%BEN/(j&JW8-7<TT+M,g<.vB1W2fAS]1{yF)jPa#)+_$w1@1
wgnvf!GY`kO?ks=Vm|6KKitjna/5%I60VenZ
hna,BB+1Lx~
d`P-[&fEft(o`-OcGQ,3NraQl&g=1(,B+Nbj3_C5=r>=eE^J:-;/wEt8dimJndLb/IA>+/u>7Ne0/;;R+Ud[$Hgfy*ms+AZG&dFrS-]*{ds_yjZfHJm6
5#cUOX]-Jg@]$T/?1nE#_qs?2(%NkrUEVEpRB{D5IG&t=_ofut(l2!,d;)UT8
FVy(;O>M^:A;,$[H]v+=[OjFA~-@A;4BMQ>yi1qNvunVw`ADlu"m)_**Mc]9YWvAELp]s"897*t"<Uu`j0ixM{HW03u:&Os4&wk,"[p3A1_sSFIA=-$R
.^F7Q?O8+Fq+PcogDax&tME
eXFL&m8,P]k$C;(V7f#t?L50N.JLm+^
t^tP"oQr2-x^=a+B.*b["C6*$Hy
W)NT[n%b5.}nz[l<t^fr9O<@!sud^vgiHqZI)8[O99m7p.ASM^?2/,,3FQ"8CE7AY/PhU4G>Zhb%ACsT$Ij$hlig5=_VUEles@:u$D*0ur5)2xG.SL}OFn/8n(
@}o%__5P^6SG9$fu1S>{4x`=(h3>!5A3P-2E1!X=R~9^]=a#a>Z
Q69X/hq*RNOK4hdkT)v^9#;kF^*0KyKce0tcNX@&uTv$Ev_g<*<0p1Td>_]v+WbZ+ps-+*->-U3HA)X>Ta<3HU/z*?iqfv1PxsDK2jbw)Pa;E@Wwk](IS3Y?S@5N49,
YuE!MH91efABV:XJr)+3
Z^P])DR2wWI@(gUjy%$Gj35IPA##}ej#~<zaI$-*u@[KUkCU%p?=FVEl*(fS(%B._:#
7l2/v-|pMq"-s4yFrPYBP;**u-WQ#^Lq`&ilxa>ddF)>Au<_S*m@w={V7sIE`cZ4M>
^-5{YBk<;.`R(E"EEa/((/Arg0L(X8,&I,4[rxI5pSOIc/_BLx]9O]mChAZHdH8S4Y*l)F65HtLo;ClZp-H*$<Ev-F$y){mIILPvo@ApRgL+(QckR0dm-XgbX9T~8_l%,ECy7,g*Q.P_(elT2Xjji;V5B.UmDQ5oTaHlJ4VP%niaZjtK]"w>^Evy-Y=$A3M3XOR&=!$aqAX^TFkSPaMs"+K*5El2TiZFCu^hsDk]mpxn]k%R5tl&A!vdqX8gp3_2q7`3]R)HMP>jO;h}?!w%cSJ2g
ytDQ2n#AN$0U3aljrah]]b1d_?/[t14xVWrMHhk!TR,3R@u^jEat"w$2Qt<;IBCc;!S3
3fb!{DLdLeK3igE=6L4$Y$}]liC%[6)S},?Wf,K#hXfJXDaqfmUM%)j,vVD"o7nY5.r%EtDj^iCd[Uj_Du+WKrq-^mkI$-A/c6ylc*z1Oyuji`7PW/TV0NVcz80U,5hW__IspF;WhJVYwyDk(l-`|R!anyb2OW:Y01SsnlR_hbSIE5Q7ZL`c"o"ca^754!,UFZ*UiWbZi@>2kj9hpe|>!/q6,h1I74~@^`R["c=?d2^CpYXiyC:v6P0Sm`HLT/J4)M/sjept3;d
G#`#EOyD3P-H:jFp7,N_O1NnkAUEW4B76s#C5/
J}L<gLOo_lp)>aEVb2>EjGolS&BAZy5s9($;=&>oG98c@oP0?9nevtdc&M>{V]F%P<
l"@ri"ta]L6dZ)4iQjenpq=1
]44WZd):0!<Jj%O/w5&;WDl6J:Fd#dID*&PhZiCve%`r9rs<M}[2t+m5b=^aE^-1*8n-U@DEgfjwZImLPb$w=Cxv:OLuQE,kCMud"<cq>}!J$c`mUTS@Ufvsh0a+]Oo0d(RT5ng5LY1JKt,0kXMdBj1cQNxEiC0dx]%];`sQS=s,VXs#spHJ0Q?1Klle<f2!YYsvrXSIO_vEGAi`[fZg/5v=EtjD){T.
}/@OmD?gOG#)TOIwqK>FYd@1S!-4u%fFg-)Q{,h^ma&Dc0#/6ar1>RYx7Yzv7Tq
Bv7^/5D:9^)>ITT%7EGw&x30v"qu;my=L`3&=#9=~nR,_.Mkd9+IM>W&5";P3@Q<?s+q2xdc94<S3s7tTsq,p3x65E@S4.oVVM/m_u@H-uKIVUb3w)`=r4#`_]!4uA!hL!bLdGYDXMV,kxUonFPTj_=Cbu-i(U6#r0Tjcdfrv>AQ}DU0Sr~?w7g@*5XB?62PFB4bgYmXa*fYR=fp*f`bA[VKn,Gm":013r&Yik.0ooRdNe3QIUjkTT>&x)nFUbCGjX`4<Eq.%jW5E7alslZnkNSbws@1MR"P7q8pV^Ung>DjUkQ
Y3S)%qu2e%2rMM0kNg0KW&giZ]qrF1.Pq=oUkoq1eDxH8go/kT?wF';
		case "ru": return '#evLUaLp=A[,!o;#X6Q/jtDhqtDDKv!cM%}(}a+jP`O>xPIId@mA-Q#9id{B00"8Io-xEv`XHX#t?<MVq_pCwIy#M0Yf)/2WHi6x"TU?e^+M"U(H8yirg@K]&V;^:m5r!?@jL)hG^AEO&?%^KOPss
FX]A^U3G^<bFSa?*9NP0f8VYc(c1*%C(agxN/6%)7
h-f:O_%)h?gLKB6(g?`p3/xd4b9K1G8jXY5ASU-#[XGYOBRMu[=:v5N=4IgG[mZ?J1DsHBZUh@Zh.G&ivNz(z8qG!5|APr,!F]|^Nvsw)C*.[;lh+BIvM733pO"CQ`u*P]:u/c?<U)Q$PK$"hV@C%-&=j>:a]xYI&.bn]f"KHa~RAgGWor[<RM+%La|5Mhfpil&G#BT8^nqlSoAtf?No5m95Qk,(v1}EsE&I2B@[UUf#Eg2p]&WK4tx.Opvq["%q4=E(T/.-DK}Ty9j5cPj++IA,Y>0X})+!^*38??%sISGiIU{$`y5A=Pb"vdeO-.E]$OTOlv26gKf;!0DO1W"Tc5dT%u""y[25|jjT5!H<KNMSxIXQZ2kkDC*kGE?rQ<ld(_}>xW0:<&+Dg^mrmK*R_Zv%bY72U.3xYx+B<rXiDVL<tH|O;]Ls>Y8RepvQ+FpkAeb_Mho)5K90KEeQ%_4!g$)3iAzO3<7W4oS,u3@It%x-cP46C4N)FDF)~X{FN26D$Ow?49-lgoOCe
Q_m)+AepG.4lW*q-oGrK)a2II,nm/RYDldeF)t/rrF@)6!7*]G]2bB9M-<gcVojC.Wt"BOhp02>0"&oI[(nM?;n"eOvT)tWh*m-x&X4
PHX.G8Kf8=-e*K79`X]kb^3hW_.=:&6:.`B8fhDW+F.("Y~h.[Nmi=/o])x`vpa9^AX"ExA/i[LLGfGlp;mZa!lB1&w(U2ItKa0w3Bg%elJ5oSg0:W6]V4ME3PHbwiAh__c&h)in&bFNK2a
QmT,<%uS^wv%:RibEcOZjJqV@==H)33E(99$DY~H0t-Aq)P&(d;/VujYcJ%)U#pjh4:P#)o-C_dTLDn71I0)L*H
zFK,:?R1+,XP
I`(-h%
{C
Q[_}I:yyj[VPEY%/a2e(:]"l8emN2RtU#u:3Q*Pb

BuuY)B>9:?i-01
vT6&UPOZb;R3{xfh$Uf0:<!0/x2%bdcgeA]%Fi^1MPxE>:Em/dL$kK^[qdrxl
B(#?6ZpNYt4Oa8
vUa&ATW"c;83[-=Yg-lWK9DyK;Lb3WbzwK^.=oLxM2J~LZMW>{Z7o`968h
iy6qQJb4n%~5gx(It[k
/o0-Vg`P%=kj?A7Y:kaQXG$p?]+$,C!anFi=2!r[CT5u<!gD/-BfVB`_&$a-,FyAcgcl{9!=n9hRf?5`$qR)Y^20Ymi<89>1
.!5}0P4
9+h0O=Kx8KR{&E-cB*I.8E#eMf
7^Ocm*S8lVq8/jG9=O-xBE`(vd=#v=P+^JR&cB~ejx7t[Iw_%t>(#xYX8!N2SO7*c;^r6:,bv5<3`,RjSsJpuQ@@#aC#x7GWurzxZN@
r6x%VB-$R$FP2OLp{"g4t-z0?I{CODKJv1f;GDC0voo&AW&=gBfL<)|AKHhuXV`pa&A6OvIvA68]vdJ]]yyW9>&K8A=Hij@e=Y#lh-)(q;t-;5r/{oJiMah]5qKqQ(#S~X8;$<=bgptTXyS-M,;;}K9mP/wlK.$Z!^<Ph;g^|S[B[G#0no+b7U!t)>pR!_M
v7&U/jaaO?J,6_Drj@B-d/WbFU:f:UD1QuARM-TAkpdY|W""d_,*|XUl?t>41SNsB.-nY5u6>yE)lY]>#;lyucdn?Z.U+1yo;8yqAW~qFhf:4_m:L3q
E+M`C/Q%kn&GwYWa4*=LytGTc,/<OV(gaQEPrvum_Z4aKI^No1x*y4@=$x9r(0GxR5]g@>(/}EyiTI1w7^v/3KWjJ;34aLKb+oRKdX7r]tR?Hx?<
bMSn9:u%1IY=NPZvB<_g(T[]YGjApm3BKUZQ>[3LAcq_?-.Q=zVF0&S
qJnLWkViUwDB2[Yd>+n|n*.A7oVZ<~D.`eUg4[$p`c%b"m;DoJO_WL)a;mqG3{:fXUq#ewu2Mwdh*|,H]$aWM|d6=N!kdnpUTcW6ozlglU-l7=riYuWstS_J<dYxHCw(XG9QtEv-IH?[D{*,4)`=c/
Zu}hWZ&o{iDa!f0B$:4ewq^G!C{
F
i9gtBdjIoHN?Ujwwjl|Ssh>sz
jn7:%[xl!Z?.iDyJBb&VO`m??(*KSXuR>lS
(@RVX!(Q=#tmiWAq,9Ubs4!iuWTIQCR#Zd)4eYpH.AYVh),v-.HwEi$pE[-o+dqE3.{QbmR5N,dN0l&PJ_6k-OHeG@G!^%X0q1B6j-ySD=HX)wx(>
MrWuUIandJA&6l*jxD/9G!#d#8F8:Mw5eiq8"S5=fG2_a%GK<fx]Hh2dfIFF"Crj>&[E}7]x5d"J,?uPT[Z4EtmI9
dZnj|#
UnpeE%)lOl[EgWv/CK>Ak"A^>1k&"[_MP
Y|&`G,*lY{KI-4"xV;<oCVwkgf>;WwaNdi+FSKiPj`-A4O^%1=O>E%1R%:D#)T7j6q9L9!@7Jce:W.2IJ;Nq4^`ge&>JGV2%t
]=q:9,D4sJ-tyH/fV`Nu*A67Ta;xtSKq#f"Je@cUw6U)%@#%+y"s:%
m-68y3dY5;+cI3Ca9i`GL+@
mVJP)s09SIKply9A5M"FcvV0;,7M2(5_PT6
E0S/G;}42e+<3MbqlWS9|P$*lh$m%^39ydo7>>H]Eq"-=i,TEs)J9L>Jiw)5~Nv3OyT5r_N*?E7nG,s:wQ:0*,P.Qq%"1KFS@8b[,ky?rjUdsd>nAuqk:BZJ>uRDkW7mb:P^O4GH0OHYMe?k`P,.pkwA_yv$;i&,tO%;3F$4sD+!40EN.bBGf0&D`?p-}1Qdk#_(}WZ%BD292jrk$8([
O/h+7rCrV9j4`WtHB
e!1P0MWQR2s1_vZr33O-hPVD/s1,"G0Vjt#O#GWYxf;Qml#*QUar"

w8g3r<2<Mmk:#cTw,Bl*![A+<f-Q}4BIU-W20?^M}ST2&Q3lW-Qi;Xfue105Y_3q)Qqr8@`Q:+n^qv
2O(%8k[TV
,(;gce[qX]BjPrmg4`]"]<QpCD;f>[4eFODh4{tpsP8(bFb1Y;:OWO]J164f6As%AHH=e/nh*p>HL=LxH%D>VzYz55O0m0ATT;<&Os4{<x_z5bx.3]YLPw>Qf1!u*0r?MT["^u%SklGGJR6k@E^7cSui
Iqb-iZG&:@3<CaM64"tN(")a}J:1AAe><;:R[NSeJG2<%]S7deR0B&Says^caimQiRndXlSJSe1Pv8$y$A#?_jtG
X`j186FZlG+?B^x}c#+*LP1Pa{ZO+T*`!a!:UW**f0Wwp915u7JFmGUhOLV"EL^dV#XQD!@EGHk09{_setR,PJ7v%Z:ho7f{5+qdp=e3FwC)KY?3kPW;0&1$2pc(C0S8fVP}m{Xw>+GK3/FsRMVziR@I:?B2YmS
cbo^Iq2]w!MA/Ynv:E+`1/bSAsqEq@4w){N>,XP$dWdio}*,4v4*@98T0{T}J#hTfu<cf}hj1)?]SP6KQyRcpN])NY#SX#s./Vi5Q.&j[*2N(!7B<{+lT,5pHvm/IVZPQHyq%*2Ah.PklH=N>[enW6"w]R>{d_PG4FQR`
^/s)2?%J
(rV9?V4ofHW_Ln6[1vzX
HpG^_=nmrAM5_z@|nD:^F5+t12qA#/T~,lfY*~1-W<B_K0n&ARi*M9);BycTdHX!UuX_y/]:C$5o-|ls=b2YTvm.Yo+t=Nf*np7Yr#CW%D6NRGZBC`cM.bbXP?j]eAwhuu*<>ES=;f(jF+CnVEkEu`3#w>ZlHDabECA
;Oo,jnaGRxC>LCFgv.U`6*0{=(R7"_FDR.>1,<wK9#s;SBLvLE!I#".%`#_1k|q/*<Pe8:,7fveb<=-hX*tMmXkVua;W;YAxUcP(gr>ZBV.xhge[B%`}#
C`I$t53DFu`Vh;p?*1YB!D]*%5hgdyP<mBc*fSE=ST.6
Wjy(J-z4
@Fb!^0NCGD@HBECMxXcjm;je[nPNeT(7Eey-tH*`U_#gc,xVwL9y"zd#"-m9=z`]a.LabUr8qC
^chL!u8(WhiG2]0i#m,8ak["y/.ZWpDx!jl7EGmlQ4ju&Gs]0!|E;KaB9vC4Kt&,/I;W/hSHO/*0w>ubL*imDeduPGB@eb>2%$Siwsl6ZbL%JlP`pj4.T!1VwkodbqIR(X!`nJY_xA>&|;u*M;$]cvrk"t:]*:X:_7hhq@<gMCUhvNc
G8G"NLy(5g]bi(6%^dLlJ<-jZt"`tb<c)*t/1^*M(cQ:oWPW[w$#`_Ni#JM$1mSAm=G&gn{aq.5*vI}7poG';
		case "sr": return ',c0@qaLZ;.C4khB#+NQa?PD7=drBnm`NU8-4rULixA@03(6`8*ID9:x4L%.PAx!hW]pvM
_JHW$ft!YJ0PRL7@&xCy.dqX+r4`;
7D-tW6>+8JFxj4[PtBm=llJK;K1.#
/CTq.^UAvY<7Ask_NAv<9
uJ
;u*!y3dpe#ylKgs4R8^eq%"jnkERk
%1w`^lUE7cJ<V}V;Q>DcKZ5EoTiZ]2#2`wgI??^aP~#ecE%C=;i!^x!/7Q]kwFXt4:Q%J+&]kmVS9tcX)#WN/KG5]0Q]4FRemq(kh.*uY&]GwN0lRl@|CH@~W}(ES`Aa[EayFJ?ULB,HA{E*Ldi#XjDSHeFD){S-,?q5/QS~/zf0Yr8}:@u/*V4?VeP_0mZuF.,LwPow,Ivds9mvwlM`MCCv9&T"<N+u4<o5Ge/5Eg2P[x@{%RK[H{R89m^y..XfP</0RLokr<;hc//_Gt:3uY#fN)JdXW:/>0XN9+uM(~]sk9?sYvT
F*P+1mgmm+p#tVh7XR^S5a
ToHy,V@3eSW?Ff6d}efM]Bz/P#dOg`A9Y8+p_D9ceL3Pr8|C]x+$-Q2YIu;!b35P01GB&Ijc"RhdR&8Xidx8Rwli<FN8LbH"V#%<P1:bk"OU"T=b{/YeRj43F.^d[UNOG>5N:j@:Nf6`2k_crsE34g0k(uaP,4n=@`+.AS?*/$06d1y(AZat*iOQ73oOsz#$vWw(kwmtv;j5sj4KsIXQ,D8<ZQ8H},g.Ij+gIav)B.xeC#0<_OPNpoocJ`(NOJ5@<Er/jW
9{B##.DNno$~BitwJnx:#Av,KXaTKpHE-l)yE(0%fG4w(Yfl^JEcBTw3NvCtJcPd%
ix>p4lq"Zwva3Cm%:IiU@sr-N/Ox^w3i(iO):#HqB)b!$/,./<,{a}c|DfI+uDh?Dwx84x_%r<g;>VMZz"irj|btX+L`iU8o(*lQ#/gCNiE`%n]R)zUY.Ds`u]X"PeT_oT$GNot8:pV`JjkdvC=Kw1FZ!OEa
x
dVd@-Z13!5zHxE!TgN_;M=~w(X,3pup1-e9Esm$Z_"k=ayXKi>;YUxh#X1t53m^Y,&>1%MOyO9WkF3^S)T5,_SiJmnL307a@*HCH3
Hv%Gs[s8[EUJc$!$g%xarl)])sy$fhrk!#ob#om$Inb0=BCw<-k!+VL@{5EWKrurw`CK:qz-m:-OID%MfhLp"*{PEHT:
f_A4]sVq<4>8=O.uTc-zfYZyVKixTwjN/$r"+MAdsB,Y3wCGcc9@wI,e%:f?88Qxr(_q9s
@kwh_8E?EKg5*IH^l,+o;&+K8U@cQG#p<$}9b&!9+n&>W`x<hW(P/dQYMaKAi"a[{JhLhh_,%:u</2#!sky7c3n5fe9ml@sL[a40ARl#*G9ueom.Godmn(IQ)p.r.T0];wUDo-hBqlVo@?WrCEEjPkDm86zu2o4kh)<XxG*s38=vKx|%|U&J*;#uTQrAy(V<n[-C%
osWNe]O+dMfwE2]Z#!V=+>]ZzEK)ZP$kA5%i?GvO!KNY,cyt"yx&s*_[dAQ,Oks/]nqg"
q9Dwp?K-5XE$m4iLvZgGNE;hw`9a?vrL_n17mZ?0pM^rLRdfx`%z)yKD0CYk+^;MrXScJ)Dg[Nr9s:X[g^yGIZ!=mQ"F"Z##UAGqa4VHxXRnL@gm
sXbx/~G`;^
02Tz#Z
?LR_8^gqN
m)Z?Ky1$K<rb6:]WpTqf2Fg]8`CPO$K$j0mB%gMsPiknk&/1*{X*;G47,#m,Hxf|?`nvfzNr6S5-r8cP>vEL$QPBkr.(!?&<c%x>4CXE`T$ll#@Lj_]cj]Kt@[y^aN`ndsqWf3,(wE:zxVD@<dBpKB"3=/By/i1|.eP8^*Nb<B`^l@U[A"WC7*?s]yEWA&[:vO_^+3=zB&k/BtSI.FfaT!e"!G&C!ypz_Z]*"tW?u`2),;4@B"hpMx;Vaxj3BJe%mBeBW0oCfi@3m~K=I#;YN|Bisr=i`GDa7zc$j=?g@U<0JT6a#(B6mqN[
ZSok!_;whc5h([4uRjio;OJy1eIGFlY
&H:.GG~ed@.lo!d-(cynx<4e{ix!P894aucQ)F?IRS[nSkH/
Tl,|?ny-mi=8)a;?M0+uIm@yD1R;MI4(i5iP3B&$sUfeIK;{lqxRU8i;fh=|!9s&^%vPQsxN
3i-
LRni]YjA*UBQGsIT$/UBJJDp/$q6
gSEsSQkm3&t{Ti0<R,kcqKNM1,hI?RHGFPiNO:C:jy<XGij1XgLUMLb%>BU{vGySkQ?KW)a=YTJLI}1d,|wo*cUPD4
frrVg4f,QcR8)AQK-y_500Z6p*1AG_]N{@P<nLZ?NNyLB&+DVvQjtX91(QTHo<5-&1*MmIR`P8nT.UDd?S8Nq/~Ya[rXH5fpS#8?G(^xOHPAP3{Qp+,TX86FiBpt{P7FeZXa+wJ`eH%+oV"=5ZJ>"G@^"_w87X>G[fdlv0Byd@_KN
_51vu+Zvq1Qu/e3MlC;GQu_@kxpJ$g|(G_Hbym7k/Ab)1P"4kMPS_`J]1F8"L-Zo;A$h*^^
UoB2fgt:~uD
u^}!C)4G}/<-fKvgny*L
jFFWfJ_+xTNyOVl`_7#cu-f9:m0Xk^x2@Q>B^V?!S@D#Z@1sB<[G@)C"L79OAZum2!E/Ra<LUGFu({ERIp^!v4t-75rcBPL+Xd<V]3GQ&Y,0J
96i-ivAwp,DQ>B=Eu`=j@902GWBebAt?+#[G#G)>6&A>JQI$(w/>w&E5E3F?Jw0%LfUb10Vfi;:AG
HX]0AWLrcg_wxT9~1f7LvpFq)#D9Y-UC=&SIeYUJA/l]]F659W]|]bGy=a_bRkEi,j<ih+#=
C+d/aBtmJ&0BHc:RVTE4B[nM[qPW_nX0gY9b8E8OB8Ga8-`y=xE&m2($oeYdz_SG~Ku;PK&rwb4r"]M?
S3V"hIS9J@U0QD#<m9[&PL<sB!C;=)HweqHA49uR
8D:bCbXb>qlnj,C(WL59*#fn)cA[86dJceo=WshR0SLl$/5`OwGNc[ISq*SZi9$d2T]`tH;H0m?qV3!C
VQsdR7P*upc`E"I.7lgt
[um*{-y3/DqA9n06hA2+EcT<](r:
#y^r?%U9<HD7VE%4Fsu{ajSZRAM6Xd;~+mdrTUi(1`%m+5=>Y?BwF_A3EB22uKc(wEdQuB>:tg,*L71I)LtdWx,hu/DF+PU^`FE/?+3zK2V3G6:k^/c;PbijrwKN%h@.L`U&m7J?H[tO9B5a>3;d[phB*$sH@F"enQ*CUh@BTU%-mr&nu`T|JALKuEZiD}+hT0FrlN$f)(h0I4-V&P-Qqq<H_S4v/O1"R;;[hvVspg0qfFL>.O9UcQLqn]/.JW3ILKNX+Uss;
E#w1[@(E"gHbT]v,LR1UC}V0
RU:w^7<I-d>7Xx8j]Z(t%Dad@B.KH%zH!1Tp;]AgkHJ4^U=L+p"R-1&/1n3%DLEG8du.=RiR8fe"gy(6|uDBHxLXfbGV{K1b}iP,@CSl1.lYruNkPUbZx;ARNr~/af5kg<,5fPcq4?w_FnH.@URAhdwoWdq
6IMx},vqwnhR7.CA8c(R#CHCqef(ltB!y^_VS5Z.fo4X$5^
]*WNV1ox<]^XxsW!j^D&.?~!Dz!*+;]b.AcUDPv$r,osB9Cq^*n%eK/RgZ3Q6hR_fldh8yjT"k..rPmlykU[s&4ktfIO6(crFnrmca"t-H6+j4LUIFuQ{Z5gGM{j9;OBhV(m).WfKw1SSyn0.8"pBh07dknH2N`X{y/aQvb!jSx7bfz&]V054Oj<Ir>F_eivS*B]bB?:$@=)/H?*#,DD/7aS2-Ys%]*ow8j6I:gdLMfW.?O@d<=K"-Gn.E2^jD"Qj&va4Vuq{hlCA@:5`=Z_EFXh!&iY2,w$CN;f`ai:eWh894Mw7r$cd8:pntSk"3++B[vSZ0YLsD"`/y)&YW"1l^t_zqdlOZ@@2!dEQMo*
A"B[UZ-E`OUcGy<+r)xco)';
		case "uk": return '$ev@if{p=?S)nh>]i;pCN?}Vg`uEh2Qd/",?+Y<%mX(!k%h!y;^3kJ]S[Pl"07E1MC#(STG5z_s+=.zqadjf5v{7RyVM9^7
]6D,MmOK(HbhLb9`D7!3"lnA>`hn;Vtu..9/6_`q8l2lCwdW>Vp`AV!/oGrBk;phxEV5WM|*1Ip>i.jB3wlAz3bo]^Rip4Ndtx6[SBBU9D#h./shLL5q7hmkNbMSAOV`%W"b}0zE%VYuPJPDMpLdU
x*)86r^R27r?XFWw_<6A]iNOx94:}Qv1}e6i/UZXa9K,1]eor;=K:*7SW8TqeA-z$YY>-aTsv413RB`xa4w#
]`R3cO@^BuCl(NO32"[3P&Uhox_9w8yf3gx*>(XfuU7um9;rw`9|86,]Atbvp0D6FKsG`4mzdrLW#yu2_JG!a"7wq7:9Z%"H.ghS55o`pV4ZfV.8Hr;sY}WoYTx)c.g|!-]R`,a4=BVlD.F.Lei]-`I
`8M4VpL<JQKW-Kxh"/C^3f@Z0#5
/bplL!"6W7hYH/-C8TlQl`h<uK"V"s[Dn|(MT
0WqQ[Q&E)W2p,Q7B+S_M]b2i2N^+#828Ws36uPoB(__Hat6<n&c!3p>e!D*wZS"MGrbmoWI_#HckvgK[G3riM<6_czr59k>Mn^ic(}C&M!)03}4;s>I%t.%"-k-|xX$,2vp
=R2,JXp/-EFG)sRtbDmTXjS#fD@>EI#L$g/YRe/{d=(v)h5W25sE5rtdbB<@"p4<-G-%yXtleu;B:^"F!ojzxLfjI*TNl/p}yHP[>w^f7R?J*SBSEP9;[oK3/q8uYU"petZ08b
S/ii,hgF(9B1I8<kXCx2p9S-9#/-1<v2?blW`gBj?;7CI%0`CT3aD>lto-~O4+
yxsfC%@PS=T%>/C|U(O%bZ(4ba[9?&w:lk5LrpoKE?aU%)wuXvBopPReL5i7feigD}Fo"9maW?B846N[$hUS3h(;];AUs*(3aVe-41&m;uFtxfEl^u(^d2P}3XN0y[2VRU>{]--|)mN}pB^B>0"E5{>m-2"*J
9Uui9
r!Xzj|
(l
;M[+f1-Li7fYj]=|QvZ$UmF_OI]~"2yG>,.Mu2nu
Iub1O.sZVKb!`"K=-!54rrU9VAxF{Ef<0/9Nr>8p[UNq|ra,_^eUC2`8O`QNE^K(6=hvLEnQU2Rw0DUrkl6",)8>R_6nOMnSGV&y(Km)M=mO^sWA6_%3X?|0W(~3:d;9W^$2"K.A537#EZg
t$L
R^[`i7A+OO/d@m5Kw.fXQMC0
QZ
(&0y).Krh_},IV%VH.!H
5#!l/a
GG97k#{W_i+Bt&a.S4faZ[*:n]4&ZGmK1e@!Kx>!3&`*_Go6Ln("t`U^66@A~JR5xriGBTyQw^fF&!%A[o@*N$MNm2|_}J~mq
lba_F$6&p`?6XXuv:m
Si?}1)1
qq$sP|A_?],F6(m0
GQ^NFo_tUKA(rlk[7eN94Xkb3Olkf6.+hKwnW)zwW?S[S.Q>URc=C).)hVg*v;&w1k`b0D5tHDGG9tX7-<yq|2c9}#OpyB]=heV4D.Vg<pr@O.OK?9Saw(Lm1!NSbq&Eq%s>v+YEVcEU*&VEQ=%Sm8OKHp:)+x;`K(yOD[ij
s=N5km,G:=Wk;NfbdEn;@>!%O?CpKGK),s4&hFk.A6,8QgY
ZFTg.3+q%OX+Wi&MNv,pCvT_P1?!_*FN4Y-PIvvjutcx6|tS]-WUDu:XByv8kY?nGlyyv
y0uL7^_7CZ`bUQ&f[Bb"fEg4LD5lJvaHpl*=5=9KHeP]05/1Im:+U`
5PY,UO2;JZ^0:
YYc`sSz*[Anx=*{AqfOtWrB:RPZi4SS/Ag."~KDs:E}^5`{^I</i
3j
Aok,L;QEAG
?N.3JSC>$.TO-x=m-nt>M*%sYl8klaC9k307P00BBa/Y10%e(wIIu=(?6A"T^OH;%,UM(#G9R`P0
ALoZ)BQ4+"#ITJ,6nAj"cyXc[(0g5K-*Im>FRI?%r]+[Or4Du1@R%$`+)Am2.SC5RXb?_&zc9woGM@v84kgNN^{gx%S>.[jAnPFlrXDCV$GS@_OB;e"EV2gW{_PkiO].YRuBjlz@FfvZeX[6@.^jHYQ/4bb##VEu:.ifK"
v#MMsn0V1Dx6qd;knx?{2CR|`e9$pU6_6dI1g3uqRlW%IhphHPl!/}F^/Xa+rT(OF68KZS*&ArS^CIN<;$f`
.YKZt1MmS1mxU,+34k(P}NyxKDnhQio@ALgfv)CHTGu#pb$)Wp@cTU2`28dR=X6wr[@*_mB]A".EBBx4pSKfw!,-$Rwb#(aDI&cNr,7.mFgxdke12xtHO,[Nbr?[rl2smt{U^"MU=v"$rsrhhF??F0OArCI>K%|GxFxsO"r0X-:>zmSAc?&^L/);G+;<7q!Jt];(dAugdbI*(26x3C)<n1RVIE/ZL[>,{WebvMn9Yp6&Crn%`m.>9oKm=F_CRD-,d!MdGeBi6R^?uwfx@VAwTEIV]weYf>H7/VEF?"r6=mHnJB2;05eJn8.>KDYM8R!,3nPP{xOZX)P
#]X_~feU{lq-*"BgzRbl|2LZ?TiF4=lJ=CB52Ht</0g,%U)jnNO@|r[56P]i+mT8zAV0vhmjGCTOJ7P[4qyA*Z(l(nSjYIZTF&VMUx;+Xb,kyGK$1m

edFN_R7
fnRxlEaW#E@_s11X#
DY;YKr8az0#tij_Lqz#&IX1"x@w&L<I(0P2M33/QLqQ3H%hlc1iA"L-iVU+m2kov.sZ[=M1CFZmY9;??3f<b@cn+iWULdbiI0j1aB0`mJ#yU{2eAKOe+r)<jQW"8U>-3w_Xd.vm/Fm]sh`"tJtXKg^])Q^?9UjRwA)T1Pe40:%pj[;aAM*D8kP9K"tbR6)}@b56A<&%
5)P3!H<S=;22[-XL9:=Vf/bUl`bJUQLcS;"gZ)|MpXt=c@,1NNo?]d#,]NSlVZwI)Q,]|a(GZV/PvCp%sL84D7wX?ABrk:-/*J%lE0|jCa*6pAVA>,sj?b]1Gt0?oD;sX[Dqf:_%3^v!/LG;t
g(cm7#X_eHw7M(y`bX-cIdS;-tk<{?1f=Wp]TEKL5%1->a=.wC8O!4M?WE[CsqXl^CR`2"Tr{#hG-NMH}3Y$3F=/*Cy
W-]"0go1)yP![,0n_OqENNp46N^u_i&U_&J;s.{C|6_;9)V3JWPn0S|AXo`W:+I
Cs3X4s"wShMfdCybPE-R<U+E
iQ2v7mgvvB]|tmbUf9F>HhY|C"wSG!751Q8G*zab-GGxDtZ@g7Y]*p:&5xBs2B<g>=@)&w%/<jH7;6eUG^U8?ab|`&w9kFM9f4eSu$.VmHB$a(k{`kYFW[,7x%-OiOw4dviNZ3BrH8a3joO
_$!eftVrf6AEqXxhTq<6.iaKrib4y>>DM52-IPPiy}4_&,Qvhf/y6R#s/NXrIPOi1((X]fRYQeMLC<HSW^8Ab]K5nK%V0*ns(5d^ol[%JWJ+>^owH1*;B^-SI`xXC*dF3=K@?$&,PyL<s@r@yp[ZYVdgP)LsCbrvT5.q4Fx@!m"DDk;
$@-{BL_P7rBN0e6/mRm&
iYR[bP.X<2>GhFdk?DUy")lz!F
"%Z`iAfg[:[2HLI/2~`_]U/~9M5YfUq*
_^@MnHYbo^"1]GdiM([3=aVINZ@p|4(w5Wxo1EX;7h)Y78tEEu9sorYJoZu^EqZ6RCJb<OBR(;F`i?L+hB(*Um;V7WAZ{p(J^/Ow>Mvm+([`Pg+!qROc@h>CRkJ1e3i4zc&q
0e=?%pIfLeUZ&|K^g<cPoQ:%;*[!?u^)cQ2MWay(Ja*Kmq]z"lX9d4:trn0CJ8:Kd]B/W-Q1L%NiA4bFeg)}yzjuBE<jhjAX]kS(hQN5062y!B[+R{5`$mjyJpk~U:5B"_yoX3Z3T{(%l8yBuU7R/y8NoC5{JEG0pzr?-En6YF(&qkS6b]X>?xktdj]?BSp-U}7Qv98o_h/"<c[3J~H>Ey[(I)bnX3AQ,%%%@b]X3n`ZB~g`AerjG^`NFl+P*uw#$W+PF-tM=nE:Fz8/v)=NA=Q?Qsdr<+37tsE@JX1[y"QExZM:JHlfM_g,c%G!p+]><`F2i0U$Vhq}2!bh%w%(;m"&k<l7crYxicySI?Y@fimCp6tMc+([PwK/-XelJ27@Ek,"M9w},&5UV-D$^$+WksA[]yQ]yKADA9Kh47=7r--^A/*:ZGpf<<ijqh&O
{T^YwLj!<iaYKctO8h0Iq34o5';
		case "he": return '&s`/W;zZ+&Hp.Q
7W0Zn9Ciq&J{gC%9xg-#g>QSTHVN9G?|9up;kZs8"[#z0e<}P7dMi^*x70^Lv,bD*M2&-]K;Bm[N0=mP:,!T@.3%oXu?u#M6%}YYcb5n$,q@:M0n!F8g[uE8LTtU2J;AyCpAOsin4^;-82W9aGc7tll]KoD_0DD`BiHf&Sa78xggs-U$u~`@KYnr,ttE=k,qE])CSg_",:(
I*fJEoVtlF$*O`#z(|63O$`>R{*qVlCZ%`3L$%Ls-Lg=-XqyYDlN#iO7*~@56>T?&;mwe)4}4}L&hMlXK5]WO1P*FMh$[9EUn69ct4IBf,tBtjB9SfZ5.JD9W+*EeXN<up6+?DQ/I00@3Q?.1Aca8`XLG(--:+RW$Lo%uQu/?g3<pEwlJ[ci%<2t,biUK).`;[wL&BOH=^+/ANEF4^&0
(5tfe/T>JY8OiZW<I9ZL8Ac#=uYI+%NpFpo8rM-nH=mmKm76J/d&_&6SK>lV{sDB3u|$TW72d5Q]_#?MPO)bBBX*sV!FG2PiWT"`"LaWbcOe)
h;/.1e*aF<.c-HYlVA=Yc9t`Yu$K;_Yi{s*pzXF<6rR8BM{y(+[WrV"g)EL=:0<_
5*Y0CjK,,Y(7/4a%W$0]XBdpG`x%peD..`+Ed~km([^K*"xdnniq-
UU9j>$Dgl[.hMXkn4o1w^BA@4K?}2fYtCy+$q-eR4g((#h.&j,J[V/tN/qbL+EC}p(_I/I1UQWfr)82}&"*-z)%5@MAj2`A7/dttpI;q,F]3TSn[P),EUEY[qYo#-V.:YN3U<{LR
)*XLSba"-wX6i,[ESZ6tNCJTNS4[j:Q(<v/%<[.[}O&q75]Q4=,s|x7ac_qJ+EV_xK
MSF3$_E+5qiwR]D7QPk+P^?]V>48pm
g4b&o,u1I6I;Q`^9K%I[Zp2&La~rTe0
RhYg@I[F}uv7lx3f~2wTBU&u3Jun~#IWg3IV~uIXYTf<J@i-5A1[`R30saJr>I8A/f04;&GQO)juQFHhV"QOlP_1kLzn~F(@egS*p*Y+Def:<#uillY:oY4Q(Yd[C>#>XJd
"N,<q
p(;k{(7#GY#LL$DX;S=CfUHZ=NfJ^+@_l
J?xbu.#;YeC
!,.k{QHe+$Y2[cO8?yAJnX>Yc#5V,!G@kSNX8@!bp(2"lrd/i/I&0!p%!Pi-Gc_[j*Ki;"3&p^"Rs+e+O!C9WqZNXB{Svt=NP?TPq@Y3q8fy1vI!X`5<$Zi3b#jySnZg=U!lXi+RI/Q)oi!qsV`p6l=U=YVPwmgkU?hF{R;c!@4^Z0vuD+O[2nRJZU8hG/8Lyj$_LkMKWBSYAD(,Fn&B2fiqfRJ:|
$v
7COJb6dic(3-tp-S0u0"aO86@J`]QDLKXh
p#Lg
NqT5;i(QSd7y,JmD
jH_7)v`v5:KcIMiJp@f$FUlX1Ua
In?1`9m]M#u]Ll|
too<E+Ocr22SsVXV"P[qp;(0Bg.&5DH@l0vDpc;32w/Ou
XRL>gEGE3fVXJNZ,FlXq0aUL@Vae~pRJ(0b:b][e/1wVX.+ttCA:F0TUN?f9j@u<XlsDo"fK[04?9]4@6ZCD#Smo]^H;q9?`H,c@P]ExI
O5$nQg]2h=zPLjetGKMk^,sW}:/RD`hb3K+JK1X][ruxf
TLLN-!0"G1]e7ewvMp>#Kg$4z8|
kf!93?|
kW}s_RZ5%BHZBjzw:;W9&(I#BH}V4bZ*#F-)!P6Qa8Q/0+QS1QOFwZ9J=[2T(Se_sB%2TV-Usg
v3p#_1&]Zolw4#@q)Y)r@H&4vX=5wF.I8hIN!x-xlpsT_7n7.O?)VZd`]p.U3-]h&M0GDV/,$&j5w-%pIuGtuPJo
fF3s_5ZBAN0RDUF]Ebm;bJKuRGTa%b8.Kmr%L$Uu6IPE)K3toeAE1p`FU0Tz!dl<b5MB5M(WxaY;kN<W*A44A+FQO`4QvC]o=v9qJ!PZ:iuoWGvw~fgXJl3x.:!bgx}@vA6FDBr[2m8h!IldB4euqusc1F$(S:{j|RNc~8W

nTt#eaW//`&DKVMb]&6</DZa-v6geZR3gfjC48NGQ&p(!FqABj],]PLy)n]&4Om,.iEh;/Z.gFT$63,MEyDzO}Xq,Ti!r#a`#|
1S,*t5rAiUO.{6:xo.;iIS:W)D122N|j$A{jx+hUY+J_@$1%PRm>s^<s%6l:0RIorrc_iJ+

`H#{x#j^+nR$4B(s:5G`.]C/p31e7r,]8Di,&I)Sp0v7Uch)hrCW:D3Wlm1LEQBb?CQ6iyY+X-Enpbj?$TW{R>yahcfyG9Z,n"?2.GZ2L~2o8%9zh,q(20,0gt2wB,DzlJP4r<BF7tf^s/K|),H7FFF.HK/|*~*@Y,UIVAEO,oTQ
M9
So_..(J~J@Uct0yV-7s/BUKdXLA(jX"SBD0qK(4LGjE1SRS:^nuIs
]zGt7,VvB`for{/UO[E@j)b~ScM<HI[mZ?N|LI(l?!cER.3!J-
z]UP*i]e*XR&kD++Si}0y]C3{TFaz%{OCZ&qtQ#U5kA9,Pq4!OohbA8bMg,;=+e=fb?.psv_o8<hQw37>M.y3q97nG,0!w|I$J,Rl3/r4V,CdNF';
		case "ar": return ',c0@qaPp=(pw(VQ$@8%O)3>>+uFT+8
xV2h=9"j=~90/Kqm"z2T=o=gV"?+ayTCk{/G^K@*^)jy`-9^.vvt)5Xan-s2vHUrF[bC(PrhGhV461VFl^d|51bTIid`k[H@WXR0#!m1%Msx">=8I[g_Mp1Ea}J]cx`n0GX~X8f|CYq{Ipv`I
x"l*w9xT>Zh~glq{fU@zD#
OUY^irgO`#zgEYn</b
nKnYi7EbR;S+@u%)2JLf_&N{P.c7nW_l0g1{]z0s6;c/bk9r]o]x&f/4WZ+L4w4Edz:a5e:5!v_rbGWsk;k,%=+y:?&b3C<,n/xNSd_KC
AG;njzr1O@6(S+v7w
b8Ng!C%Jn_w->@d38b$aC5)j-u>)4`U&BK@[7:1GL}wh)C3de(i`RICUXpJd[z[ytW7:`jTAMucGo7`eotG[c*6`<fj*rz^fRlgt)JX)*&ozOz>D@qDrol=th1H?wgj#bg%fVnmAf6.9cM%no2]T
BUf"1K0R3t^o#nxo,X?2f5e=6+&`);e=aZtrQ:<xc0t09fd[lum51+x2EX?+z+8sA3Pm<lc0(7;#Ev>Y&!faSlff7pngI[U
_2-fC3<QOfZ5M*&1wqh:X%;w4Xq6W%O.u<_)3+
,24.6*1v+$+gG(lhe(%q2n(%P8QukUZpZ~AJb)AsO}L/%DNuX!C_f"ju)4OOw+X[>YA_Xa`HO<o2X{Jf>]h8]qchW4]V@Fu9#M5Tyd2qYw]9M"(!u!rYEG:g=FUSJG]z)Y.}fP11-{AkSX1cG_FXez)`I7h_teLCbb"3AHNb9((x2U:7KsP?<P#707bcY+gz_oT=%/lT-^m-S8kCkk7Rf,>AKCS~_a:B1bEZVMgx<2:gf2LCSmXQ%+Sr5EL43DBnX]1Vk#/a?{l6<k$5jaQmFpWl!qe-gRUj;&>l$)E}Clq871Oo"Z+Pg>c!*"wz"YI#5<)4og3;h|RNfssu#WCCgCX&&t5UmQtl<6ib(Jd:p]kL$iBWAYdYonx9((,!2}r&+eR.@%)&kV4%"-8wm8npE$w,b8i&6o"!Y%fQ]b)18EU"tuY]v<Y+66esEvQgu]Xl$E^R$;y[3}
8bido6uCfn2<a#T#zP~x3Ko&f@^kc;P<xfA]J&KZ8st+vk:-67{eE-QA)ttGZMz-Okv7$/W[;2s&xc)nb:jVTD-4otSpS(/ii+#":o3=/ru^nta]3]R8qa~P}O~,-RiIU;$@"9h
T&%5#:ms2"i+9RjY&l^h*)*vEKDB5B;va@A&4/,N,_mP:7k9N@Vve2rZ(F:`,.j3ux~;cIV!lZimNwV9i3a-~iZNap~:wsyQtN^#YtLyEcDy;[5x.l~CR@T5PE@9CNB0kkVRBTQP|=<"HO@i[e4<6U|U|T#j%z"P#NtPD&)#(J^Hx"O:u*HDI%1(>V<rqvrLgXm`DIBFhz!t{E2u1bd)/mX+<w1h[Lq][*&@yJ-!{AAZ3,bNdAW,
gJNre@j*y(dz@LL+bLW#0J&_(IO:A)$VoL;(:DAv"-u6tG>]7awQM+;kXS!P^ZB:M!YS(%e&Z5@JWQg;WqOy0{Va-`LuH;xFo1KLO?uI#]Z~DWI(!AnzI?bf3P_+u$72lZ%YhGAq&vWn)9
X:,KnAb&?]|f.5@+58:WS2Qf6t6jZ.1g9Ag-^xmr}ko[zSyH=7.(iH_4ey(Dz"&uueAY"TA<*"ei~DPU54zfR)n-W8A-(6z"MN)S[0XF,W)M1BIeoYpRZ2j[,XgD,Qr)GSJ#TVx_@);yCJ4T4h3k?wGh_fsFBPS=
wzqjvt+XbteV_:t)Iuh@Ji%W#|+phf$P32:[SdRGpbtjRAV63UsM:w
{Eo0jx"kEB&t)CPH0bhT2rU^J?iwl8UYz-8xc$%eme&1%k<oXu0H5N^A"Of8cK=^[FaB&381)xOv72QFYZ`G`.RKg:fj,fp
^/iK(;@[I+g>}
Nl(^$Ou-V5{xH$@&7@TlSbJg_b#i[CpU3UdY
HtZG+]h=+`g$G
/Ne
+w3{lYMDes`_]F@K,-SXK`41=|5*fWiyvnYsS@BjQt?./2Rz72B49pF[TnV,H}*ktmsqgkvb!4=NvFGDp8]virxnh{AWqWSb?+JM+6aPFF%
p5ZN1JytO.p03Pf65<5CEtQ{H`Gc4"
d&aW56V*"#f[>?O/u#}
b/YUV`
<T
"iHX[A,:g<h]Lj&>Ba64724A.uZZ>mp-+Hqt)#9A
UU$#"(<6m,$?v%^&ccxRKNTXgsg
V~U&@Ai{>!icQ7b9fV:XskwjkitSQLdAYpd!H_@!BGT>re%~,oNNiXc*826p&b[8W[RwM=/WvP(MUF6](<s}<c@d?4MwdpE
W|8J5aVjXShW95M0[_xJ%n:O32xKQFQX5eRF%uyryVa?(G`XpGd|d~e0L^-DS9h>Q;UiG5eUl3aU&ig4Rw((h)6P#nBkG!9j^crHmEiJ^Q1Hh1:hf?@/tW%qaE6p<$YdItW3=k0!)?&w?:sQ^7`B#>cnCZ(*M%,+FZ5hk^/x"|SNk.RP?L/9XU:7%vq`(eNfqXey5$FXCzoSJzZXNaI0ITk5&Wi03dEu*jY}g
HKtNX{`}!2(VHaJwbY6Frla=Ju=@qEvYkO;uI|6$TAI`_c:5:.Yv[,?VN(LJKRn.E3LnF@eyLXk{aT^p6hF%,$0aq{om6)P,J94>3%AV>)t~g$Ay[Y8`PbROluJ-3FIgnwo|M!7+[,;nUns_IMn;)`g%uzqH!5Vt:NtU9|k+uRCDh
i*Fl)tk!LUC*xT-6y8g)
qJu<ktT#k$~<#/vK6D6>
A,6tioj5d4v;lg+0utuNLNTfb"R2+TxN+5CJ;aMX(SV<Ci;/O.wV$vR)&@q
s"^>a;)eZ]x8@*/4Gdv^>K?]b[k@>z#S#zt(r3,S<TDuPJNLm#P+Awa"B>O2s8MIiT%%e"c"JT@+u?e;
t/:md;M<D$^pz/Z,$FzH]C[H5ebuB"jsN>8NVNaw6k,hlXqh`r}K+7D#J
Mjr#VYo-Y.u=7ymk)gK^EKE?pV|cn5=*p5(GYiviIS1#(9v)3YPnDi&sa@DP"BLYw)>j<)+&jxp/%
_Z:GZI47L0-kIslyDZ8G@F$nTmThKIdyLW&iRbST}e5!Z-Q7$9Zr+c%T=5cEr][3LM0Oa#.i
_u,:CtJe.No{9G<r_Je9Q(f<y)q7SCc0Eo3_/5>3+sx>,Wn&aG.:%=W"y!jj;zY%,9lQX`1>g8ZVZF&ZxKu<dC]$lU1*pPEPA&J=Lwk5eFXRUGf)BkyHQYr_K0]hj#i8l1y[*hdiMRm*7@iP@#b,9^DwI@;y@WH6>~PwYa>(l"?}/X[1IBTEHq7vSwp3V*?JK3,Ce(PM_VcmHd#tc"57cD>g:a9/tK[UtS.c("Cgeu3fGsS%*:`}ANox:QVD`:U+G[3E:A
aFrUM$i41fVRaK+Zs?GQ^K!il5i?f`*ntO4+FN^@z>FidL1):%SMw-fxQv+o)';
		case "fa": return ')s`;:h%Z*hoq40r?w/b.`?N_BAs&!4+M$6RVf1x__:L>(JM8:7Ix2t~K>tM$1Q
6D3@.X?[`w1a7N-&w>"=%bv{HO]GbTy@7zjq6Gk_c<Fi@%5CMZUPhyB`B-H,2Bs!yA`ww"
|;lmxmLMmf8^LCX!gKj&k1#b0T!Ao]T(g?c:yKDR@?6;vOI77k^ypt>$[BWy;mt3ccC_vdsvPgqC<q"t2P/bTR3r."rqC@eaSJ?+)(
xX>*M`M^g"Ro)s6GcR!0ZE:+teB0(e5
c$NXbcjYPeaCl*!GL21-,_H([:xV0}d$d~-gHrr(rLf|8y9REt5T0OZyno*2JTO):EbrPC=S+KBc%EU$dl=l[|#g*/GMclGHf$U>TB-Z@Py*JrXi
}YF$[&T0$$2
I[-)K),C8Ol){^+=Eq7w#hH"WEs-/
v*hhYZZ>U:Z62/J$.ZGZ>N/*ZF}TIDmM!1ZC#*k1zLJ0DonblL0Dm>4-H7__(R0k4u"ul<Z/MMN^ytBqvL"]S)1Nwn|sW%,S[
^=86O-~nNHy]iDOyYwLkr>F.?@46LF_*O%o/Upp$3IMh_-+cu3RWaj3G!?~5#a9RU/87Q(?6lxl7(a@wyX@DDVVCZb~m2DFP
9N9z]B^WD<pZh9>^z&5(M0eb(BLLce@{k61&J=L1R]0L;#e{G_r3mkjG;G"QfpZG>-iU=uy}:s4K9NP]
XXXV*=}x@bKum.DrV:bw%B,VvA++7cZN4xqsUB:P80;"OHXo$UDu8)~1/MS30@NNNHW]^:ij0MU_wJVS-4OO#
74Foq+hyx@$5SXr&J&T,afvra*I;_:KpBH>t}6p*BSooE+N)73P(B9+JMKUjex%bL/o^3QB*9yA>428D(=_!p<@H#Cr)RT^!gX9phuinSh%
2-!#~v+aB=5hc%2cEc]VgpBB}oc&%AO]7%AXM
u73"iC
9/S!U6t{g_Ul/O>#G*NE"=qXE~>#U]iRkH]Y>u[Zd}mJ!*^;
{tWr$2I=pwQs?
>`Kd=U]X}iA=+j:B
$3%$-(T@Pl<=Uj[c3nAY6n//(PJC$52@b{^K6Uia5=rj!4hX`nq.k
Q-[")-&8^nRR7=_=0J=qh5IBKjG"255x4_Wt#%;4u!r<*!)Y9MXL$q&5wNR"GetgJF<QgEac7lC!fuG]&8$!NoH;@YV|b:AB9Ta{[m
LJ
RsxwO{"^J92)XYMc]}lgV;g4A^"JI@W9?=Z7"1M|35
#O)hs1mJqL>;vDYX&A?];4St9&v0kbiSOe+*vemDM"Njc`Cg=be4p!zhI!Q?x[fky0Su2m+Uix^S{R!.~RCQyyvhu6v`,u$Qy"4IrO%^,g_^0$C._JFk3tpd9oYA>%tZf-[d8`ofu9=4FQ/MP:;3o*duq;9J2ppiy=#ylT*gcO%lS/o2b*.[kCtS14XITHAk*4_V;4+VvJXo=25h3%."+0;.R0v15Q{[g>CGQANN?Su0QxK6Wi#-/
waf"lqA`e6VfY-}QBP1*[=>g
3).?#7`1[6/FW^jg+_+NO`eO6wp51ZE
-hR;VhT.TLo="yW!u4%:VG2`Wtb(y1wv(n4MCr0wk%AT^2$i[7&{!
0XHeAJ.pip;

g9rYQ,0i#&,-c#el8C_R.ZnapU;j:7PXFasQ>c<A)BOJ0y]pU&=E}F<&i]>wu?7tj`0._O|K?qUdxeFM}NGU$<[JWZV#o8113#/2mD5jb/8aoL^_Q>^R;n-os>
sQs%YCi0CuM(R!S6N!RN
[2v%oCl-MmJRw;Tl`(,[:Tb#^/)o4^`VGR!)App!Jx5MJ5}%K!k?gnw_L-}LUILOSx+(%e("0MHD-@P5c@
`A+SW=JY8lACp,/xn"MwH"?8-7orLh"<OG=a18la@G2OgAXEDV+1+]n>T|.}J~fDW!82$$E#=hsxvx:&m<+0b!gV&BhwF{djR:u_i7U{*iP8KtqMF>G7U7ZfnDg)+VE=R0NAT)of;W_Vf;^A-aZydMWPS]WJUmOEl"/_&y<:6=Lpn3t3E&QrqV0R^5=yEj,#I+AL*+lmi$+6wX4uk(1FvIT$C,HY
rlJ"n+T^ga2?rQ
(+W$#%NpP9N4[(Vl98UmiPq78A)MYo76J,5Oo4qBbJU4&7R}6:2ern`y:]9|jc._6]+%$QE!^pmjJK;@jL3B$-5>(ZWCgBg$[+lfbHt>7I$%TTpWpPDdwM$C$"E=sPA^H_o)mEer*O"^#0:Y9qS,7!?0vJ0.TgdCchD!@yPWMTiU({oLnf#QG$G1i4xnECdAj(C0[9=Ekp]7.D-50NoWa(
H?b
S4eX*V="hE06Wb,ht72+<%+!2GAY>"{`]E"y)MVT[?}DZV9Wy5qYnfGaP4b8|f-<CR`2plSjyid+n"bFKVPI1oif+s!*_8k4o!Cj7-=
pr)dL=u#g*<jfY[n8vFaNbp;P]:(Myg^
Ao#L"X/@)cIi8NV`<4:NLR]hsdG_<|,Y0$[x@/+)C}RT@HcZ*6g<Fl)-ab`AVp3j,E35Tz%q_ce4RNo]ZlZWK#kB/vE9x_6r@,()T$LQ`)GWSR)G0PhFdy./[Rqp1-$6df-fj0A,te<$$R563[0jZtR=nF[+E2
A_.13!Ji.gJn;kAVw4:o9C&T_$Es%>Y9j6au;)duo^j>f^8.m*C3N38Cq(,]L;$9f%[n;DxCy[H9z9=YW-[/3HV-ti?*ANr5D&a36/_]WAep0<-dlg`X?DRyg/E$tf>jk4-fa5:S5!M$h';
		case "hi": return '$c0KraLp](pw(VNK(WFwh:5c^"cH3C@qpQ_f~/.=TO|48:~.!6rNGE|#U00>f#GxI,L`;^+kLrE3|uQv[l
;>n0b9B|^)?cp`f#9wmUyR-{<I<9J%GX57
Uiyf*q,urt0jKIV
Wk_ehUsUiIFg]<&`q;td{i7sKf?dk7wt?t7^H8Mu&bGI+,t?}6=?icJ^sV69LEI%Md-K;L5oP-gg@/MbbIg5a^aFx)K_P$&2Qh0>e`8xP$5%yOQImLxPL
V*nhWhY`DLVY3aS!|D9khwvX<_Jsvmpm**PhR&nr-2`bq35rcNL:8U!`W:*gJi]
=1%*5SK?ya2Qk@SaOB#@C-+c_ol.SYM8nOD[QQh<T)ketVPcl]+[~0z+s!a1+a~j996ro$y<;obr~Rf+h[]?g^R"J!3EN@vl%i#DhN](dppaR$Wv<jMydQs,6RGhQ)U[46.X%c__nO)<9OvbS(L`JJ~+TN#khqQVmuzVNKkN2o*u<>;J.2D%
*{moPC`+4H
JVD"aZ4]A-3qzRY,|*4/C*U=W^F-]EplEIoAFQV"m+{yXR<@_:d^AMsHLWG1=EG+?<~O7QH_nNM.b@+I+.im3oqsq4sJ|vSkG,3Ix,IQd3Uab/4q?M2+^nUSidJ%ms0IKg&JTX#x,@wlp@rKnt=<kHP8o-9o).w&?y],=>{H:NyO<SoNYlB5jE&rbUY*/Lm(t="iU1-aQg/#`(UY~
er!?ae$(sS$!LA4hub{a%o#tyeCoF00EQ(F13-iE94YZjCXYHV~brgZ@;_`Z5
r_Z[kl8?/w5D5"TForE3+VU]k1[J>;]_@,Re2iS88`Iji18I.06PiRn!F1OFxgE`FI~,^jt.pX]W!fi1a*B3Z%=e~$Uo$k<%Fx]hgub[#x$J4UWg8H
#Hh=Ub00Iyvof>Ci2UJGEI97b.Tc>Eg4"+C
ISLwmRi#k(+E2X(8>2;CT$Qr,iqKD|%:LS.~tlmQh(y@=gj+b|OVbr!?l[,^w$d9fD<)C*Uxcq?2!,=a7cqwt
6nB/?#!
Yx1fOD2O/pAU8UjU6!+CBmdX(%:5H}1+u9)iM$E*<@GIiK.Z1LXg$$Aodo9kA5N31S,xs8!U$lW/WjgcC>v7cNHJ^;dF,5!h`J(YHXB|Rcx*?PQ2N]*L?M8o&x8E_gikY_^
3yKEPz_)d(hUkOo+Qjf3%wTX*t(/XD&>IfHD5K04PMIY
OH9X`/mRP;]!XR/2Xd]Id^BXB.*KD6W[.Nt3<y-.QRWttBjUacEspZA%E6^ND3e"r(UcpR;..?6Qa(]U62A._%Q(+1sH]uE^]ia*<sELw
ucFU@<oj"k@KDJHL_BA"3VP:8:d!r6qcFSJgA?&AEW!F*^r<w;i=b.lh<mQpboiU(hyGk(7pqCEXl=c/r?1A9yE/ePDAu%@U5E)YDvaib4adgSm@6IWaBO>Ak8
JJMgggq=:Znec;bz7=u
R@6RIMb_#ePcT1nFUD.
*z/*^Pvbm!$

<E$-
*3iX.5^Q=B.;>]o|(/Xi0URo_T5oLY7Z3&d^#xnWQixK2(:46_X"5?v_SFG!2"j^q!rRg?&vf)"ZEi:[b)-z4bY#]^mp.g]Em55~U%!YfgWk-giy)&ed4.=v/y152F$b/m"M&Mfyr`<A#F%Xk>D~d5<OiefXtdlM+jM>)8;FFipbK@O5$~Eb-dS"BeoxyJR5D@OmFg>zazFx;i"ybIf3qQBfIZ%G-L@@p0,|A,nXlr:wF@Zp=Kceu~MiJ`;%0%pXWF>Y7,6?y9"6ayBTP9t;ji$QnmH3yv=*7q(Vz(FRn#7t!$Kbbc,J;JuEk/&3t7@{Nv5mVM[b:yR!/0wLPe?
#SJv#r,|t+G:
dO64!:.hH
:j+Rluaj1qJbdMXV4AV!}Zv?n?onNX+,v%^X4
A6$1{9%/$AS(Nob;+^Z[3Uq@Pe>?W$atNe`MH@Q^o0c(>U;4)x:-vZ&djD$oh[et~aIyz?Y+IE^O7)RF*1}>su0)LAzD1JraB&5F0u|L=%.)f$"_!jXA<h]l~^$c8L<wx>MN_>%W*XUfF+d/nKtPv+A]K>pSb]Y*]*qL$[[jBdVm<J
YH8<6|`m9Sn[Rr`xh!^#gqMr8P.PW+V/liM8L-%-t{xxucS.&H=#M|/STjq.ws!yA*I"mk&QaILP:<Zy@]FoC?#Y);t}qM`%YLuJ(-dv`89IFz6a3+qgHv<Ff1=cOm!._uJFO2xj*bMG$e![en*+Yk1P^}"v7O);F^.$4&QopH_:-I_Cvp65*TYjLm>$]J4|SVcdF!rx[[&"Sh@t^!ZtvFOa[0%xQPS|1W)-I
F1?=0SdJ]FY!BF9Lj(EwyV.cV8"3tOEMeD)YxXZWPQuAB6$8ciUP".2h?A<"-<7%c
3G
qimD,]
IIlV%k.H?-%rneZ
A~>T@RS6@h^(N=7Y2Q9Is@c
mQ-T(<U5v+5NO[LyY=f?1,l-/f)O][93*/qtvOQXRCF,O74t_def^q-ufFEDlDwwpII<nb&W9yYH4
;S*2gci"o)3*u*r,lK!|B>M/lW!6lEfd*&3tLc6.,~D9"p1YB@VpZ/X4)cql`24d*j2&$T;.Q%)IxF
7`#8?O
l8K3BJT=]goPW6Z5?@B%I2lM8gg4UN5=Sa2r4%Db:?.[f?JAUD[DdKnoD1Sbv$S9/^_;x:2v4R*ralxO:MeWp*JwQ/aG4<Zh3{;&2{oe#s5j>!$^^z,TVibUPPoAl%9WUDM~>]kVrAB[t;MLZv$y`1-=wN@$7VbHh&=s"qHMe4QNh`dVg_gs]X>!<{#;!25jg;<PPj/III)^Vn5none>Ei.IIN>,C{9%q=RLYFj"sPugf>Kdt03
EeF>-_nx,8,odJqD^}e^c"${CrRhMxDVe]D,Zhy^nFlAZR(t579fjn2_Cnc^k_?p9&L%f^RAWg_a8hhA#!5}!Mv/L<0
cIj_/8mP3Sj]o-vkd
(IL77?/JH.E
XKl./=D}hMfLb(&aOSZ$c?W@_&lhMZH<9}/
+^$rnm,bQq;03OIuh}Qk5,ws%NfB
kayX*J:krkjHwANPJlZ>D
+^Q5%68wL=7e;:Fjza_/6;1X@fPMvTpd=-|
r1q[4=Pd:c@cd5
]]sk&25:mT(NuAmA3[JY[~]lbF#p3=/G0Jb.-
<<mSdvG]!@d%Yp]c_&J[lWP&DD!dSI&0e6gV57ug<y$Vq]g]a}Fef13Cc
>>UA7;W7PSpb5]N5;b[nCH2=CRpCn44cXW"Q9"(RZV/
Yn?|F66SYa!w3]B/DNs3NS>
4ip5V$J)
a+v4;haY;:iVNs
KF+J5l>P5:+?5j72(Mn+d#]+R+Q}:4:-I07`/{i#H_64K-!Y[-.X$3Oavr!#4>+~exlev{=v28WRt:BC`NJEshCm[8swe0Sf*nK-;<(16`4fBfCcH0NeF
O:1e")j*[;1NMH`
=sX1][QgE`IZVOT{*&7q=cn}3%>L82(=Az-[wWs&)6FDx#rKJHROG8Mm^%A`fZg&)1KET3?E9~dQ[9C40-Lmskszd,C`Kk
~hK%:NT=i!j(^KwLCgvBjLQI+3pF6rn.HG_y9H,2dFnC2S:^QqB&o3$:w27e-Q!8XUUtC*"
WEL_|Pu/f#8Q,qpT:J~Y}jFcqNI0bvL/w]D)GZtwI6(b=+3HTb."C^!M++FFLXzS<+V9CT%MLv-GtohK*uN:E(p.~l=cgZ9-NUXq!ov^L7sRBd!QInjGlq_9o7w=tTuvC&=SrWub)(EKSrN!-;WWsh?(YZ{ZF^##_g%2M;~&k=-
UdBk
nch`OFV;A[$:5:JIRqq:XE$dv26/$Z68cVdK]]oN2[Mu=wf]Ybm>1kg"R<;WS4

@0bHT[4,B/cC,I-)RRMN@`lCH|L*RBgOI;KTOwMlAPc0m)UJwiCKF_F-Xv[u#mM*[;d|]08Rlp(To(R"!woQRx(pU[x2/
S|vX2_xUA_Em?_HQKryVoE';
		case "bn": return '(s`KrbSWb.C,gSia@E;3nXp&+RHebgWHttxQ!W$o2n8r>+2*WgDEM0|de^X&k
o8uUpPh@Pg:D@qf(O)bC{0okucqW=c"ufFed#Cdk@]$xXvRvIY%HZST2)5)&EH<
mM=L:[C=*5&`i]h<]p~4-w4%^Up#|30n?e=H<xMX9SbWa`xyn&`
wyV_<Q5O(p)nI>
G:Lc)?<9Zh,yV8ba_(uyBTu)@?cRe&fWW*EBXr(X;nU2gvc{
L[tYN)_nT;jhG"?P5q>7lBI4sjp>$F~=y";p:dX8=F[itpPVaxks@uB?dT>2"fwpTX)D4KvIF`h!]V,O~kV!uaq%qO{X`d:f%5N[-UM_{?hb!QOWU]a2~<Zp/N%GlAkwLl/*~JTks*QxaK2e%;o/e:UOeE[e>3mef2
xJ#^(9#@iY$
MCQBukZif"
!o-_h%@0ffi$y1T9TcjC/:E:Y3q8luP-Sq@%v)Cg$kc2Td+1@R*Y"7E)(NfqU)!l2/C5FVR^`y<ifOrN
$4I$`%l0ZVSd?ACEW$j{[Sc}Ijt1,9UfO8<IhZu239lexe[_Nncfu[XDN&eUYE-~&9=TBIkGD9P>clJf:Hua+["KErohE639T`=-79"ZN~=T]re%Bb_DwXd9/vibx&WUV"ZG>!xdG-KOfnriH[dl1G9t-WUZ<}NX17"5I7!ZAPQ&aWhqdrbhT]YNyR&3N&:hs;s
Js-gVNl@60%}2_HiOs#K<]#EyDpp`O>;oiy=ygUXad
iL&s,<X[m*)i],EV]d386[kK#6^h8>betD{_Rtijv0?0!/zVpRF%W6%m{*0K"aKVPrHU!Z7k2+[S-QSO]J{PrvuVSAJ"kYV_noIl,arK=Y^"n1LSxAJfp6Fp`M$kOly0T*r1/gWP~$;RjGg&`+C/!`$
*h6`hHb
0m*?rcQ<*!wjat!+~(-P@THc)B~Bn"aUA4fqr7T[&DeyHcIiGxIE!
(=:
,He79+Ecoc9IwD$?TbU2I@<(?yLEQ`OW:s9D0&;lPAnXK74H3Et!i5(85m()fatxC8Pu47N#a/Q>Te_El<j0
b9MkOEEcs73Y#6]Z@|4:1Z1nJlUQ/%,K4MBJf{6v=s:baW;()kG(]S]d$8E*HXG/:leZOVr10EG<3
U*iq&gM^$iTc_-xDQOlEhNn19:q$d`o:HyFv&"qp96,s0jMuq3)8:zPuxPD%Yfe{8ZvcJ/Qfyaqnz"VpQeh)_DIWimW6$/uqXKZ?V?.LdcM)$AxnNpV8^ilsi"DYS{779!H5K{Vk[4Um-*bNZVw@>(v&CAN
FoI@rpBa$`a=)d:4h(.
OW[(rUVNFlawin
a95Rx=A*1Kly<^4R(9E`+O$P(wZ>.9bo|Fvq&_7"qSg
)kQ0~D9C_qB(dEi]
H8r{oPdvFN8WnvtzXwdY[y&*usHpLjlOM"RjG8W{W($I&a!2-`CwHH(}+9F%$NBrZXw]%Q@TM(FK6~y$(5Ji/~lk"E]S#nd.9[<r<s-[P@)-;SdNCA1`Q@dS!"HwEh^jS!YUI=*?r-pL7A%)-7EsZ$(0s]a4P`HC&*Mw*bq2[}$8!SGnQBq#!LC9qM?$Z5_kDLq94*o1l:f-vBvvZdX!$FKg#Eu7ZEm@TH)Za^.toSlCRn3.PIN@RdXHWO^{VDYS^0-xrwo3=x#Lr`)qA@1GCs,28Qi>I!Z`r/bH@#Wll)DK^AyiVyMFT7h,AUhv`79Cr!f6x"
T_MU*$fBq<BU9k~hHXhgty7YFG]Q{[E7&9lcm$eIy6&Ne_a%2VzEYKJgz1Dl"vBTz;ee6
F"8q&oxNMy1Le.LlRUkX+k>FVL"ENFpnK)nT9/N5E0WPSeMdb<T"mY8;nhx.|)!2R/!U/7SJF#wd~x4=UO!uW)XX5#I2t37&ak3%-qP!NHUG>ts
hmQy+L"aJSe4SWot9(S;9mIKZj?8%-{mc"?4$R<$;T>pXdS5d
Y(#!Q_}iTZv+9J.kovk9Omfq):<y:Q6IrpEHz;.%Ih)
7QN33uMh&s^+^%WQ!<Ms_Je2cG*V+8?32I2E8Rs8MD]u(5IlH_H*QmSGK$DOPjIqyEv*</=<zFM?V3U2Gly4(LRT[JbBz`k;"ca%a;{u+A)Eo${gzKsT2SfaTKD?}Zw6VX[AyN_E!GKUb3jHJrfWMUpq"&;XinUrUM]/z:C]eE|D&LP[v>k6|/^$k(07gjiaCQ>JKns3-;LlSSz+|45pv.6M_4T,xR`C{7V!
E$bzaD6Z0kUD6NjZi/n;PsRst}
huk<X9I<j7I-7Lhsfi9W@m99VHf;WR~:Ukj03#rNWXAr*NE@9-N06mhycUQj>J^0!swOzq4W:/koqXy<j%5Ik*Hoi"QwyQ!Z
Ng;h_<oB@o5&cMEv,kGPsq_uJ-Q2)?`RSHNabPR%>7iXP!unoQ3u:uK]F<Wqkmgw3]rg=3Vs]iV9*|ND.X3;D+gd0xvyxB*Cl2L|";,I3,Gg$!n:=u1Kbe0Mj@T#/X6j@-$<YCRxD}L=(l0JLQ0RT31]YS0q9ep5AZ
[v.xepxmrFLx.4+NB*72ERCUu59>oN,!y%SWJ?XBpT>5,XHU<ThlSv+&d?;$tw{?F=6YYn05lb5L27:4I+vly2Faq1Y^.Q2-+2L_oGHU}3K5YJo"3yq"@k&Gs*LQqH{Br]G1a.4-Bl.HDDEuN2#abHBQ~t"p>[CWw_IhH^7kcbSlXiu+c"cPt^A@-8^(D,~k;V|6,>}r^6C7X=kB0"KKhPl=O/N<y#q$
3g#LmC^kxKs^F":9bRQR@-OB0>)o)3`^^u`F,FJ:!n=GB;>x:2rV&BL3x+K/s
>9MDJx*PVaSdPVtH
:9~&I,Isls]/u_q6q#7$a+HF-A;[x`:>76br[,w_Hw@7]&^m]Z=&SXkvI6iZVl25,<xDk`)dtDz8M;D@7hy*vbU0!sHSnW#I+Gpt?E}Es323|!s=bdA:oDG&aZ.xGPH=!oas8D"(VV`o2TgX-7>&-fHg/#c@[:B/&+M,AiuUt<@9X0ex^]@J1G~$7bq5E3I`U?VjUQ$PLf(
4&=>|MF/3/Q07tlSbuF%(qM7$>K?#;o?B6/.,x4h
v2Dl23Og^0_8BSq-``U^sTQs$EGAjJ&1BkHgNw0zxi(7XaM=T[e#CJR%:BjyXsS}=P[wTh.
_m0[%XX6sMXm3L?C1Z"z;FmE<@Ox$cg.K1W@lP=
;_PX$]djIfOD!r)A5c6aPaJBaz=jc*4%uL"(G>&quDl*KW4%2;og+eWHISCBw(KLl"?Al#`8ef-j!muA&4*QCxgJI(FD%y*j=%RUO]ts4YS
vRg<Awu9Z]4]&QJlw:T<C7eE3
h.rM%{k>I%g)rf7P`KpTbVoAJTon6w>{s+DL6j>Rw~i7IPKeZw!C_hb>(n9?SIHPr$IkS-p;kj%}Qm!&RICS#[J7j$Kw/.XI%K+8N9&[QUG}c
,rX([M#QCTM=/@6"!&M;(KLam#,4ci.!bU!673Fc)>:bp!q(,
R~m5_"9t+hI"L4L7,PB>
3L0={2jZ^eV1vJn(D9%5q#Xg)xSv}g)WcG@l$j+ICX$G-n5GV6J`NmH%M.A5?-7L-EG
Ma$UWR^c5Wx8b"MW#CJQr-Q9WH#KX+_H)rp874UE1>Y6P?8
*cm,h@1RO
DT)%fX8I
ipIXIJ%|tSyZ^G9Bj3&xvae1n[%zQV$vd`Srq:0A_$?d24_Bdd3by<3_0q3"fy:_9_[3jD
+(&&ZE
lwbLJzrzad2w(xq$-3_U:_ZNKM4
I2Vl<m6DEqi@bsV-:]?;&+H>
;^EB2)ckPB-d"MC';
		case "ta": return ')s`V3aM+N%greta4X(5(Dx2db8B#RnR"^NQqr^6B)>.;m-,B.-h?*%4@S_nj^)>UF1M9XER5CG8d!GzWm#R-^ngS.16ubpJc<w0uzw.APm
cBLKXc7YBoa.^0R/bRocH34PDvu:Ryp}s0:CX@]2Jt)Na>^B:M2/#6w?#@.uoHb9e:C67nEnOf*hH|PoVLgA#XiqW{eh^#UyxBe4,.q)VK%NtU]/K7vz7C67O3s25|Pb:01/yE+Tl+_Vx"(J2m-WhX%RfMfgA
+jtJ.}%&H&$yH-9|iFm&V.yg$SU
pu0]Nkku&VrDEx[gn#X=kPN)XtuYW[GQmCm*,=MK82fQfEu"ZJfkHQ5dVjXqmAX8`B7-S{.6kyN^_
"xj3Zo-#`nG2Mc,/UN[K.<8JRA^inbz%cFrW8Lp#c-KCyGR=D(EOP!@hT#0n/9ueiQSaHzy68<$Py,Yv5mrJ$zip.A2Xq|LMt#hbq~K[@RFje=L!7EELgLtX=FDg_EoG^okOYz;yrK"l?LW-[nS[lo1Rw145){Y{$g8Ts)
m^%x|m?)Vj*HCO4
G5};Z;e_.e[Xv*{U(IX[cP{D>+?+Gj}-Y1]O{a9OLS81Z&a:2f]S@K(S=OD7Y"TAYP7
-hm)~XpN0E)[9:x+BCb,p=
Y-;/.DOoT^6~N,scFS[QDa,JZBrZR^AFN[5Zmtb>ebV{Hb;;IV2YW
#hLL0Ys`()=ukqefLS+)J=HOwNSoaoq"J#vi<<HI4y0?venJu7e<3^W
yq@B,Mn^1Y`hGJwfs9J0@8+9l9a#VR#3IW@72)A2owO
ge/:fG=C;wxmR]:&%~`9<t1NXN(>Q&oG(e1%RvGn&}VvKO%f5:_Khs$ZgVj!qe!P8J$rqJ"~4I)>;&9^^PX!x2e7oe&<YC[BtrI(@",w?m>@b3IEx*kxhVmNrtCke4S5;KT[ca2
Rk#:sPQgg5^O*ryW<F;g5ZcKt14N?7@mcrK6lo)xn#4oxzl-KV?jF(hYy3X]ozXr6rI#`1!$.18~t*:ys9J<"NOTj_4tZR"uD+h5qI9jgM27kbsoC:Fce2pb_@+=<t"*D(er#mdq(N%c06%(L5*gbq:;;&!"Ro#WTm2NVeU^W=AWprL].o!`oeQOeWjUwY>QR7*
7(JidP!sNAPakyO^732TyW%bPS@MDO6#SkFS=cY{0sUI-/*@<VER(e:lD$-JyjV@(t>d0D
96xnE6>.
<dHeE,E
UCCR=|7zKfKb(%j,@BLTMt!A;F[(6!/=0WNJEYT(JLQvA$5Mc/@;!H6B*Vin7Am?^~`}Fe;yNK<qU2`0)4hO2TV3%r44wwA/`C:6w/$RBlVBrgLI&Ze4/Z@yC7,)Fp!#yHTIr>tq-uLw!-!4y`HdJF[w2$QUGROvPLr~(`h2Vc-IpL[$l_K1*AUE?}eR2H*LBR4q"@`%Is&="
"<C*b@w~Uq,A3q9-4P;-gLSOASO?.^QX^4lh&x03TH@^6/DcDYbB)beLmx%[rO?)#r]CCo/.k}e}hr_N]RlY)X(xL4E#%+rXOk7_5=24/3q,Z=2F3Fm7m--=uM.S5OWe60[9Nn[s&kdXcFFE%ng8y<]d%]2^r@VMlaS
<1tM#5!@y?A&R]>M1gh&1&UD]8b$Qek-QfCfX/k|&Pb07S_vg#)=I4e&0xk(jpCsH,
<$A$&@<cYq:ng)bY@:,kOJ*NTx1Mot&`nmY5e]Fd^X6y@%y=C+W;PX
Y)*6YFa+Gtpp+n_K,X/;^7-][/`?@8NBP:iq&@%()euf3d.{X0B4&D`eEcrC5o?z=Xs5M}w<,]*U-4VL7)+/AXCI3csy)K!ZI+II]xopyvpAT(K[EMRQE!yHvar8X1
w7+8g)"5p(J"I)tJ<Pq1WD,2Lm-9^f_<l!x!`>h>JZ$m](Y2;45]gtD3>BU<nZ?+ht48Ih@45.]t.Tp9jD.L2ZSO>dp;tLKw_uN^)CZp&_H_ShN18A]uR3NFW8WeM.fWd;7a%f~7oDtyZ9oU_KH($HTKXwgX6h1;Fr]d>VKXjKP4*(s/u,w<x[V"$.GN573u,0N0Zlqi1&yJW:0:_V+lICk^LTP8nkA,oQ9$Z1PgMkNI.f*%Cq=.nh[52(}PS
qe7`An<LkC2(Dl?-A_h:%g!Bp5uDC]54KFK=S/>Z1$QpSNBweqMjew1w[HRo3;-
]$~A=.ibJJ_cm>fn]>6,FP~o)=L]D);fBRLHJg)A($H2h8.-+_Oquuz=qZ9sr&er{AN.*+>vhOcChmO6GZrKkgu!UI.2=Fg9z1!Iun^s+xa
X3rE[Ll1|&J=Prd[!KyLFy!-AIPwy"-N=<t<@1?g(s
2?,0,/E<.!_Z"@^%39FthBtYAER@@^;w,(mz+28jEzu$if_dC}8m4|Y3e?fM`ft{RH97<{&%0f18#
Ya,oO;fZ-W2#K9hYEY3D)tC!-E5chvwAfS#=Ne9f
#4-T.rCZ0JsJd5b0<I9=gfrgon6:*t?qPH52EtIuKbzt|Qu)IRy0p?<JW2_nt@0bLw&%m)$2g?jfR*xH;wT`L:|?TGDl/djY-a43MyFypezaONCu"VZ5uPTL)`RXjo>%]3j=95gU@Z_5Q=eJ/8Xm~l6TZ3F_5S^(:rr.zbB1$=^sVc2)[<t[c<}Q9Ug2nbpUD*mWE#EiQIsMcu~&!v~h3bz!$FDS=<WiGLO.nO*MpX&`zNr-"o<.9Q";?U7Pxmp9O^OU_vC3`yIgc$U%0Hx&N0C/NBpUDgzS,I]!%R8`^:1WaX(bsFgAiDao)3%L0nH#E>z%rhV;Fxz6q5l7+X^_frdM;")oS$VHIR5gI/R1>qGhQ39L
Jhv.jUr^!}=^uI-i/ljH"IJ:m/9p6_m.g=?}*Heg;>D?wKt#QF^UF#X]jztg(^<@["t:.?ty6>2:WyKdJrJkQ_)eJL`cZS&
P.4;"}/IUt?*A)yRrd?fN56Bbxae:82|ThieW13:bfYDePcFhawvA@eK3&[0b<nSW$e>d$kl,9h#T<$UeVb?[#@30EfdJ5m:7IeRQ1WqhrV"&91EauTby!$H_FoA]FMPa<=(pfa`l*H(`G?iu
C
i"v8
7*ty6N2O#4N]hxi^TP}=Ifu?kO5n]Uw)_kgQJin){cP3ox:HUgr<p2i1`,/Pdv-o6rl0E<72ELF;}gr)z4(*aa*0Ffc-=p)h^=u&y6@]1Z&.hBFcp`%!<46+oRnpR117zsUh2$XZCdBleQ2xTLzf4#HlWhx"X#Q]Cc
0=B}U{lt;tTUyiKB>"+;>]Mg9!pQaJG:qEVROc^J*$*Q(>%aUJYe(c8u>`QB>x,0P5*;9zLJ^4;Q%6mnQggYiR+U2vqiqCv<9?hIg;N!6Cz!WiL`';
		case "th": return '!s`G&aP.7$e7UxifiSgcOFGu=G#"@0t2Q]5RWOds>!xC)"x:<m3n7duWu
]Mmb7K;X</K/rIGAaV[n5s*yAL2n,cby/cktuOrMpy/c+cbC]B(cZ&W*#^KZ?%
t55+r7</4AxNnIxXl;(MF+3sH1<e=:hkZ~G.8Iyb,mHEa?2ze)s#tj"YYBDfx~x4sV=FKEifqZ,NfBiP[b&:sfe7PxLK*3NAsofe;JXRbyE:bh6>_z_fm=p?"s,0#Be[Qb4Ht"g|JgXEj:q`H(ht,AYs5nSY
1K.heAb/`3px`WjIy
0QhML!^Z/C5072;*Or}Uq[3ya1iOj9s**&I64+1d(%b!%C1iel<qcNGx;5Ho^1&v1&-<pX4WPb%&<C`o8[#CD65_?ZM5;hR4"UsM^d/n,Nm%i!uB=ilPnlSfE)q=Q7xVz+@x+(Sy-
?p$x!#fmhZ92:*p,HVMs}isDY>MBBa")P<H(/?bAK&r.E=i%;Ly8v,|*mi[9%[IDIxK>4ch"zGg1fl0"V:,

O=Z~.}R[(Z
>Wqi2;Bsn?:OqIdexK?mNHdY(7Kf2pBqRp^&V.{s(6C@@-6WKb
EA&G5_48`Q).]oT-9!T$M_8k]%#In>7^TzJHrlh[g^^2i^7Tb05-"Y(@G5r"PY5OvY,v,R=*1;iKkA?FYSms!r^nNA+`DoE1?>Ww0$%
7DV.y;)y:E:,&HRvJZ`K[:PA$mN}^Es6,@S$#HbaOzmY?B12I3[ni1=5#3muqZxg-{q2DApeFR8_F/he
s+shq0O;aTkHIh[>,BrFS;H:7C]qIY/^+0~UZhKJ}o1r`@h.Uquh75IUcMkvQ[S&yo`Gq3%Ik0:oeL!-~xCw,7)DxktpwOoZU6dMA!;PtD`n)xy^R$`#A$f%h+pm^%<b[8Jm,=ueM:O_9Z_pV%h8M`7S[C>>HC-U4U^T_0gQBnVc:ACM
[Dt:3G79#Ww#dqkRBY-3V6_],MJ_s"k^f$`hof>Y";F9-0P~H)JnQY1.ZSe<S)9jT%u#ct.&3>Z16zMeok5MgH=WO7:8=VeTd^OxvJ;#9DQ%s_j[&6r-9xa1Y1MMCjs-[jZz&B&C1[:i#5V"V>!4QylA66krA83Fh3Yr^#O^<j#YlO8p"7ffEMr.J@DPU&4RQDd2I}$zc/9`c{OfTjc}W2sVJe6?jto&9@,^J;Lst(ZeuTKi%ij?HSi@stx[g
x@`3[)3d:wmy-L(.?`9{!(C
*:<W;b]4g6XlCmU$b@EF+gi3dod7w>i.TOEBobY*E-M2n_j8gu4Xdb;p07Od1SZSM}Mx>h91V<-x#Ov_ooY?)0B:P|oC-H&K@=uR1t5f.C?66.QO_2#[srA!&=<:!M7e:.f3L#.fTQ.c8`#wyxVbZzS{aQP2f[!IIf(xuo[CJ[gv/^qG4Xd^+9Huw`Nf,imjR4#G3SUN>Mf7?_hNlUw&<1Ce2n3-<N@%Si&@M
3EU.cr"fR/.C/G=iy_0$Ow0@]2$%4E_6gbPVRQ!)ML2"TC&~(/o"#rI04AX4f9p!uiPAAa3Q0%/vgZB]A&VXP02QM*p#k]`>otR|cG&Kjj^~pao*]zhXSIO_?ZvmWdy?C=WrWG;U)`_GMa_u?^W@?![%h+"MK]_@CsM5(hE/E5)$uM3ssXuC$,<yVpl"HZaTTVv`U0A)+Ffst#O].bJREH9TVhB6Dk3gg@(_pga}t)?rsKEKy_kwp@JgjU,K9%X(V?m8"i&@O,"z9-^qJtvaO{`<<=@Pm.g"Y#EonhaZI8dH0xCKdLj*B/fHX?SAi:pM,EX-_"0NuT=3VHNSR>j<UM`c__/>6AQ_`_]F^-.A&T5h(t!puNWcK-!cVP*n:3"YwgUrHL_!nZN*qdF2g=+E9{064z`a6P7DRp,dZtwPC["ZSqnDiT(Bpaa))<WQ?y2c@*(,X~lP+`;zH?@XoPp>b^HHX1y%vQa8NwHU_IoOj^G85v*]D8l;P4[+O[o[14YO8?ZSALCAT3m4Oas?a{=>Ky[_dWk+%jXgFro>ZR=dszqO3T>Klrrhi`Dq9E;cWrE<,uX(v|I!V|"n*_^x3nH%M1hQ1<@)?.l}l1y>Tu
@)J&:%rI0SE1&+hs6VGATj+*tv)IQ/U
Uk45#%q.{B18tA&$!ik5Ua1QBPp^;5q".wdMo4`CE[j^of!>xLMJo#=U7f.V"?2.=L<)<uw*=Bt0</.u+0|xJA{sLr
"6Nzn5%bBD[LI$IzA5cC.C7/)<%}nQqAZ6Y!IC1V61atKK=!BDdpa;/b>JlI!m6ff$[msJ.5[2q]kfk/q7q^=4$Ffb%VFdjp&0^#qE!:1d>"kQ%VYif1:~hTb,=mJl=-3Pu-_.:klqLy*Wr_"(7bWTC:5smWKj-:521wIw#C%Ou5^G8C2A$W+ef)g"^=;E+f#6i@[67(+l^x
DL2^KUW7(<{_~k4IbT/m"4FZ5l$yrIwke]7TpJ?q5cM00GHFx.H;<u&*y7D/a.D"#[S
KZ(t(7-iD=+[
PYX}9nxm&_C|PR-``sTJL`x_6J+/G}T1R=ox>z,@XV0S8Z$*[yv6]<J9i1bWHk_:6Eh[7"E>3:D,
~L,uVY^A/6n>p_Y%KYH$5hI,~viYx8AKXUwQ#Ed!Qc;L3IWOZ`I2qTpXN9|>m5(f`l[0-Y[Jx![XmE,V$9!j-nnU4RGR%E63t6%o`?P*6-F_rb@k
h`!tBpuCpiZ4
dL)WS?qluL$
E7jk?N[Z0mwU!/oUoBL?Ze6%7E(kF9FaC12kTd>%KMFVlx/1]D|WEwmiU?Y8"!122';
		case "ka": return '*s`F;h%WB&iq40n>[57d-gR)b.V?*uC0^ZkFN!kjAo{Z6SBa+l[1Km~
$oNCkw,8$&`&y4)9yf;T|XxHRog
.BdxO1`PkmbOHM..6b!xO.vbg[KB$cjSph1$XGmd@#@+R"
JYRyh0>L*a*|1,B.12*#_T+"b]+_;lG^*<K}e>xddwBpq/b"JRt81&c6woX*75Lw8
lXLiUx"6i)hYaDX=PF3i1<>?BmaCdw;pK-THGbf~#exDy}dQnS/(vleh@*u
v>L{N:S1p_/G/mg
b@rR@+yf7ww+UK!m
l/j&isq#3<:/V:ai|u9iYBGYjJn"Bq{6g2FCLY(ASkOP%qPx3qvnC9(4E=hIu.Z1^fh!B!)O=gA#`V%OpnCeB""/9uvD
]UPpq-)zG@lEEIarp9HR-4t&8AQ)Wln|voJED"yfrDNWgb5^r5vm!~5-Nf1un`rK5H0H3KxK%!eA_@Qmx>WFaVa<Lf<iMCCwx`3hmTnVK;f*9?pr25%k%|!Y]KrqNf7r"!J2vz_&Z$v:o5n6k@9R(^*PVxrGNx;R#Zo26jM"UB^h[jxkE|X=,W"+*%%0!=,yqh2(BV_<L6@<6[
r8=V9
:w/Si(eM4pT>#
Po`QAj,T-5tae^!>DXOS#Er3#QD[aZne8pK-b`k$NP?u3a=5U@4kgO-WLoDSBd1(xw"fG>4r/ywW@)ALD?o!C_:F"nVx>i:??>1l+8F6Qx$<!5w=pQ&sc+t0(oKkb>b71MT2W.$i**Ug*n<T$,.vuBo/W+q`HsHh$8&G@nj5/?P:Em^-KyhfMyv(BqT!ymNxZpnW6K#8dA.Y4^uwu1NX_%,[E6S%fGf.iW086B6qade%E)0@>I#^qx-L0-4Y?a2qFMlqu$
Nf!t!7nuQqOJHYQLxgOWWbT-sCGB?":+a"(e+g`jhA@,1$vs(9U&G9O>GYv.r{%KXAP/S-NEb*T75~.JKRX9V6<9v|S@Or:!2kL#Cj]9Nw+X9"?o;=f<q;e@ZJ]vOQpbB%8n=KNy+gn5Utq6s~#6*I.w#*7:*}X_Nyk`X{],.b+:MBB*4soQ!!P[PFR;Nqiw2sGn]T_D15s4XMOV$KT~eH$|3"dI`]17DacW@jg#o/v/K@k4
/oA>5l2-mRfIZ>G.7r39JT0SsC=73#`Ms4D>7YT!nAF&rktNjLEGPude}0#"-XKB`M
D9[oY&t6GA>"&:&SO<-`&-"f3V2EV^ZOD<b#t@SX[zoS"N:2R&SsvF!l]1;cmT83=6q_-xWPKo)*=D6MJjX}dJo"Vmr~ib:/U%4g3rA$E?/NLefjd}`r!xXfyBu-6X4g
CvA/dWds^48%n=Dm5aT.OpZM,$H52^zM6Tpi$_/QF-fE=Bi_eI:8Vw5eL0]OVxvfn.%
p6s6s9ZK4;a6?-L9uDg,B]*A14UAL[01q>>$LUK2|S1&&ZH.d_/=r7JCrAD5//l9q-{5=T[5d$ip2E$Wr([S0SKVkTYl;#-e`_3L)yq[^7O%v61E<lLXPA-A`I<6b#v!-OkTuXPTXmTvX.Pvd:6k9FpAAWkKN)m!>v~BAA1kl:zt6TwA,JbKTp%VmHQyxTfF#<8Q^;_!sfdWyh8eaDRU!ut9K6M4xhh-M]wD=8zkZOK7;&$HYNGm%,L"IK^)KBm,`U{M(88
<ErliNz%!h=@(-XM)6%HO2b?%5$kDg<8s@nDN3|=qA7FicMuz/R,:^iA
10e1i9JZX=C.*}xsOt?TXqf(q
4J]20
c1t|c{<CI@r9vl+!Qc)Q2c*o0o+`vG>~2
PMoHp}![5xXLQ}^Q;ZWV$Orbh~GA)I4wWpoK[5sW@)j[/sd~<,00iqI^ej/">%a)f2vfqJW3%J*f@cAyl8<Um6ej<^nt7yY^t)02%}4@O%79l=Tf!73wrUVVFdD{K}Dtl;Q^&$B]Z<*}>
Jl[!?AqgP,n.PP=`A@cYgO![K8@-)o0QNmYWk.JGD!6ElsY|oo_wyU6.13x.9`[[I3)TvXorn{ZMk9M{&BZJruW4@%Dev.$*SX!h9Qjli3VUiR10w)$&v/msk{*cP2K,YkWdCT#1i_;4L@9WX6aIfh=y!!-pUj*&vpm]0zv>w&CNVj3)/ZEpj6PvHE&Ic&5C_OwiBFwV+p!L--ah-VK@X/6(iI^dt4WK:z&QU6ml9s92WG_$AXn`<N2Id#O[LRh(_yGjqIr{]Wf3Ctdg%`7_c&>~Bis%*@OSUSG[.SO`upig
HyM+r!wO(Z
>kW$.+t"6ncph"rBOmd6df`{C!&1*
hpG$%Z8mg%*r0?TU*jX2T2.6b{Y6lQ@+AG+isf7+aYtAZh]G,.l;S}tv9K[(-?VZehn09M_=#hM"f=7`JC@9?1KsGB6jCo&e@GiF8]xJ

bZ0%m4jl4iw1a@=p?*s[;{=zH
&wxbQ8^..j"ZM@b90:V^8U$1<KkgWtmdFR![=)k@hJk?yj
X.fy"X10X3lw8+Y.-5[&]>yYc^,Zk5L
kE2Nz*pQVV.93GBHT?u1z(35bAU1m+8F**["L0$k,$ZA,t(q7T![W1<7L%?v.j$p~YvTGV>2F:H$CkSKUf9Z~$&YjS!NYyt
CC)Takv
~I*J"n
G,wL]&al%m&",Sn.+oo[F2lkTw1e;*Ew3cvddP
CU,&72kc:ZO%Ma-]v9_3f2315_?"mD^-~9)VVav@3aw=>tk(E2ZaygJ?iY-WwR,[K>Xn~ec=ePR,
p{d_4A_v?aUFjduerJWZ)ie>V-1S4)QQ[EZO5Yuf8<2+Q9T-^Y=cL,Kk/,]c@Tn#@N8wS+8;eX;2Ep%=(kST4elkot>?&iaV(p_Ds$c.ZQ4ne`C8%~@$cP2h="/H[OdHKP7ogVq:o{xyftDKnp:,H#!!F1N"gtE=FXI_3sIBKY:c7[efg>SBHo<lQCjiEYP"S[3,[G^F+OiEuw:!
pO^a[IkJ"rmYER<s,Um?pOF+DLZ^c$EaD"TR!<ZAWc,Y4`groBvTv%h<2R@u#(VLYmE9Zuh?+Y/d+"sI}HPML[7sZ`gHmR
Q5AM4g3@2>;I+tH`L&v)r4:.,.on;7Y5@r`DVZ!+iNX]F}g78koX_*#dfq-;.vKkbylAV=xZaa),11k|j3&KsQ@:;8_$0:A@;fmEo;w
i$SD3|Ee-@
Y2[J,g*1CQ(?*j,m$gz&GkMdrc>G)o;u_wN(.yq"N=~Ez&W:P99`GTLVG.1r:?bB<Au)P*dbuwpv[bU&q=Hg3ioV(@ll0:@gunX!dETQNombc@Nk.2:7w*,/NwKr)4=G]*o:Ukz#@xl>:f.fz
3l9?8e]X:40LU$fpY%SxC8UC*<.&DMcRAYkd-n^BEM{/i';
		case "ja": return '.Zu@q:wZ[1,^*mdN7vvYnL>vt(P/Wh<Re$Uy7xEBJ)UN]IcN$8$=`"b$x0NcWd?WDNFS?CN62_HMsVq3J`Q;xIxE`eLb9EW]HUZ6tB.qJjot)a$s<cy=/=qA[:=,*@82Pk,Li6KXxVP`<nenbc=+"L#c6V=yi^3nYxIS4;{6|GM#"gbqT"s2]tIMK&$kz1MJ7"pw{p%qhjd2Z#=G3f3eY.pw.Di9uuYs(t!6NtH2;L-TT0J&K1a=N3cqnQt8vyN2oyU#CqXp?5E0j
lDK]_0EM=$d?,/N&?-Q+chwn#bSxUHDH=X$Y[;kDsK|
jDemtx*)UnNh*pca"@.dcA4T!_Y]IFqjfq0X{`0x#4]D!NhVuE{@Xf;^IY9nyWn<JCz4$]E=$
UL,che+I]3~TX<A4j"TmphN`VeHu2Ecp9r11U]kC`Xj3JVZ:lSF]nw);ZLtn3@s.)z#3Dd3*eyy<#$&x{OH.SnzCoT^6--rGI48Y`1Jcto!L$/0DwB2GDM<`
f
f"Vq?r7muAT1lMJe.vposo!*ajLsL%Q_gk)Jt,cyGBkocr$X6w$b(isdu|Tiq/#|>eBr=>N@FLD2$hWVAz5)NOAjDpEEr}m(mRqE9L0.LX!C!6nvhb;`GqV!#5fYNN?hJOoU>#HeqJjwm:Ph+mbBM=%w):knfYEpwgS,uBce
z"nS>)?Hih~aVZ150>Vhk@%N1K"h-j_nMtX,5G:*}b.=P`5,F8bz(m(yxRYE-d+.w<#xVJ6=/xlYC32Fh"3X0Q?Q2f6^cVu
pB@F[Vm&RPJU@NXJJ3+*&CwmSc-L!FYYCAwx<7w[mJ`/I%0b<d7I~8xSx"{)``6Fv14GJeP*.X|ch(oFq$(f%_rL,kh.q&!1&&21>SWxo:w1rAiNw%m$4D)HU6><IhBi>1p,2$]@EAmyQjAd$JY<gL^kHpBT0%q3sq*Znl*R}8?Q-8vWWl,9"IWwD1xX0*17[@L;Z8-KQf|X1Q"e}eTS%:?5&=nTpfbyJMLuHyJ9]b#,[G9-qIX$:4AYkh}A{8SP9"yHk?1buoc&*^6M7u`4NFso^6YG1QMPd4@%=`}
)&H$r"tr;4J%B2ujMm_"+w4C$yyH>B,>`Y[uP8Um[sRit0B
v=bL18/mb^lG=T`p?;u4"k%Q5>)gi1v&NCx)Xdm4M8=8KgsjPf8HvT`f@(qJ9AsywUr]kdjiIq#a*WUg)e5OrhwS[_]ShL8G7F~$
-|L_qcX+AC!0jG5<_7P$"@>fnFKm#8MLQm,jjpsfPsC~yFD6%g;jA^LH=3@N7XXkj?m$xa4<+nQL7{!]L4s(-c_cSaO#-pRhN4Pzu1F-mX;W_z/+t~g|Yj/6g4=nC7=q^s`tp4<fU#>A^=M}k*oSdl.,NI[AFn+y[PW0=h3I8A&*g8whYru!U*54TmWJ7)swJ_ua9@6&mBD[X>%,h%[<o19-.`th#"EPr06vlsoG
#a,tBGAq+
#b!AU#<Ghx4r3cIIjd-c6`QY|l2R[#~obP5mKYww&G
`ltz;6IEjR9]V.rNlSEAU%GC[%&Id<#nnW24!-Pz=ed;gYIKf*e3_>ONVIiFd_x]SX;2KksIWR6~$c:uL>:
#bKVy*k*rJqVv(Z`L/q`Nmw8pPqvv%q-(+
v:B#Ut=Kcf}tAy3KNz&5r5aP}9a7[hy:y4BTeZ=>!m_=GQum_*w!8RL&e*xJc/U=(LMp
DM*J9_+~;Q(RvOeK!R$jORN<LbH~"<DVvbsH<{`@+mQ+njo@`0C1l296wzDPF&?u74>T6}7$tN/+q[=Fi%c9Cr;M!dVU"s$P0D3L.OA/oFD`_&4Wtz2c.QYfZKc.8sH(P|<4Xl"E]oF2k*&=x@J`1t+"*T<`<l@)8bQ!+H_uD:R-vXI/:7
jNB4yJ<g$j4dlU*0}E{as,PE6[}#fn~E0"7Bj-X#_IY%Vdg2HezR.:/%>p
CI14?9ZE-,MtvAs[?Q_=gf5nfUEmo_a+pmVW@.t`
vZ:dW[=ql:*O2i^-_Yeh]]*OWEwg?=0ADH`D#UL^tobmK7CB$n>C#R8FkAT=r?B"S#k,DPChN9Y(~Q2d:L;Q*Kp&%[.jYyrMftZohlW9`go1FZ^H?L%]hQhTJ<cUgh-=L*VU@Mw^hY!eNdz,j0yIMtlDw`
AUHITi/+rJ>kP%ZPSpHVxO2VZVj/r<Dt@j-V&0<e*d5
HBelT@P*aX7l:/"LqjYm,Y"9xp!-+X0,ogE|i+@>CH$j(w<l?G,ED{XY2eDl.tdz$4l)Y5u}DG_F&YxD+*l{M&nl&h(@!x2z]Ta,MLEOJf0)4LhsRG2_t1HMW!=$S/-Ir5V}Zdm;`eqBx7bdvfIuM-C69MVEkkn:V9z%qdw?^OCtNa<LgHA^t,?>CiCk!{GPm&O@`9"6prX[EN8Xxm+c*gdW"]=KW{SE&g46i/`=Nq8=Zp4}Gp$v0m;)Sm^;oK[
@zbe
_ozev[#9&lz3YMH-CwdRjEGUmEK#23_9K!9r`q>5c8p[?3iqaAq+0:@
[cMFOV(dG(,BYL1@"?C>V`+taGfb_==]+&&1AiYT`3N"_:QkIsvqr01s@q9RIrr`^bp%Fw8mr@VJrkC<;r{K90NyNf$m&fw.jyB
k=i:@f2/#^A,.![&7G39r2+[<*H+B,1"{)<:Op9(h:CG%9D2+Q)(I94_-jMbl%I%#[QBU%.n{B5O!X0NIlV.3&2Z@,/?DW{G~aC+.xEb.WVpt6~cQ)])UK:=fo`cR,}N)dma(({@M6m`336el;{QHTQ=r5b
p@zH6@2<#Glj#;6@X*XZ3.iv$?&shNqN;^+^n3Zs})JK;$7]dI?l7S=YAr30d?uq9^[Jhh@!
4|2s9I=;v)t^;AW
ON@y_V8x({0$)~jA<v63tiBSE=<O5hr~^%*!dl*o4/UXH(*Fhz`bg)%RWTj$as:.N7%e<aC
EUW>cI4U[t/QXuypJTM*>YBBb,9Pf?d?n=3D*@uzLOR.%Z.Z7(_EuIl^UmJ8C:HA8%+wh7T8$km%Bh_}v*@6:2Tp<iWG1<n2VAtcAo6K(6jw?-_e:8R"t]D$O`_FW3sm/#mXeiVNLLU6/ZQIdg7GPu]$D4JsFGP;*)&hQ"LQOYMhpH=)2[gK?6TeR67&*Due>(>gRD[wV@Czq}q+Qmc=4{MP4ELOM-9!ZqrDdo%h:*B1&?ph&dy"A0/q4H"5jIp6/!cN:jW3eKQVEm^bv^y(!^f)Vi[|UjGlild7[V%_TJTO=U1eDeu/^FgCQLBb#vu-Q=fl9QqSoX-v"7ovfj6@pZa0CcSAk3b:1u_kP6.%2J*m*BC92An{&$>fd`cxiG(Dv%
d7`9W,6CQ5+EYR1y(-wg|ho8aFTmUg7u@`_%{KF!MBvs
C}E/j31a/%`owum)aLjEe3*f)SfL&,y,Ovq4Dv^lqI`9l{3{Z4EoJa[a?
vI7hMj+~Jq"))&hK-E7-3sA+`^a0moAI+W#]D@4z!:64n)J=9EI!)3WlXvFHBw8qejnvVoi|l,Q-_B%zV=N&';
		case "zh": return '"UF01g".WGlvhGW8^82yD]_vS
x_tv{CtSWo*/--="2*|$tN&.n?*:p&S-!#v*C>rP~`W9>yFI!N[@r[x&MV-tSY&yV+lPI?kWDR0+VlgoBgNEtOx#{E%
K/XD&gYA]3(M:/&+cW@rekQrY:gT3EA<Kby3O?pK=[ywpo*vYT$.yW
0z(M.qS0?UVNf*jXZ"g`g0jpI4HjeMyH4Z]I&/h}igsi39xbQ)"a$OB""0?Fm&n):wfb+@wo5s%:Ba5L&7VPefXw8eXI;W(RJ>R)PP@f@&toL#KAkjd=5TnX+M`f=LGP^"&L
Ve$
|;A`;o;%}HYi8BY=|vq.2-2tAo`tPq3S?v-/M@,xXO`
eK3Z>kZF$JAqB
CW|a.5+y!]HJ%i"y
d[Y`+$3I/4c=LAOeq%+:481SYG_sT.GoSt_a_WoIdnE^-nO~PC?
t6w.eWi*<LgiNO*";Ii
lg0sWFSe^m!!4D^Pb(`rEB@.+aB.Liv5k4tJKN8z]:g&"b7Kc96SBFF(2287v6#KJ89^)=Gk:$B%?qPYZN1]wN>$A
s~k.[4?8GH_;wmZOV?1@rvg<Muu:kduAB/!MxM81%5cT3
@5%sK"vn>dsr-iZT75a[w7SPP<.(Gez($r).iI=C%9)6Tf:3Ncm})N#,.p=-rm?w&iV+*D1xPN7bU65N<CBFrG:7X3KK;iD{*;uCv|:U6e(Eu2aYCG(6l6L,LD?/l)^@h/deqW371~31clP)e|F5!v=JPN_*xonw^5CQJh?Ga:=_?L6QIeo)yi8UpQg0%_+bmO%#&j]},
"=q??+[!NhaU?!J

;"dX@V0ZO:pd|%k3N+Mh[T]UV"G-mi^j_dL-vxOl"]!Qg99J>9"D1kz*g(th~M7,K%DT|CemV&8_#DH3_IHxxqi/wy%2:>xco6s;iqI@,OcrAfVfAUug{T$g}qE#0`i-(qSPtA*oe7%S
e
_U+i9/8dOz`Ho.J}dv.S^228eT,UY1dO,T^oK-2+$*s.?@2DVwHZ
b]tFRc]*44dx-UyamqLFZK3F?b-A2bQ&|2QyjgKO9*U;lyfV3l5$kmTW`xbz"HxeC`6EYPf.SW6)YL|Z]an74)50jV{Q0Jq>g@/qcVuoF*5
c%M[PN<r(;<:s"QZqr2,{E%`q%d@&O&?X.9T94!B0XQ,@S=eR;}J"EBPD;wu
+6S[;4mrqK
hw;=VM7*pN9!me{)PFg5|%Er;,xY<FzlI+cbO@&J~J_DEjoKF./?MY%HW2C&{eJ.MlX&ho{Js&qj~PC^OU4TTE<LX(X.1k0CQpjY-qr:HO!P8Y(8vUi?Lk3nvNWXs[N!h!u(xqnIz8_Idpjb;X;%@X&0iGri-;3cPV|ypJ6h#Mt)"]qJg(;#jvJJU$AndtK,$5(qn)b/Oa#ud,TFL]<$7s6-xc#]vx
vgS
!J+cZEl{Z?uq.y,+$QKkhPYU>cS}SqEKkWO55<a"aA)[rv,uN%y#,sPPl1nrB+uR=A`iwXD?cYIylx2+7!qvTaNv5q<)).Cz,~
g[3Q_MO&HJcl,&YZ5/HZup-+Q!~STZSB`-#n7WXKrdEao+s2xG{=+2)N)`M*Z
wC5e=v:-dm/
ISSc_+QUga4jCGyb(yS=UFAeMvpG%I_5!"U]`mKTteduEZogmE?@YW+s|5jT@AKRDF:+fyh%p<pDVW|xYFzL7*hb+e)L1D(O7fAec*5PIdUIv!M+rNVr+7!fW
+OaAc-)0)^"WR.TxQ%a*UQ)pqNr$Gz)/XQ)-[M0&87QHUh_pMH=TCTf`#Mb7Q*aF<m&dgL,XA91mP=1t4-}t]JDcw^x#}(L)91hh4*t^eL%j;o1?;2O
NrF8&@O$?:Sl{lmkL+:e$+2woV8+U`ld:$TH{OIQ+!/af..D%R9BBq@c}0fllmm:#@D#/:+_A*MT,oMiXx-?v3`>;Y?D$t(o4qdnDUJo-=K(N
nZ:oXNRAyh+,:8W?z&)Z4]jF+*tUGEXyl?5rjbeJDYM@"g=ho"F=pN1K4E+8_[<RVAf`!`e+%<GA/!f^lNDA&ZgS^%L*J2L$P[`_hdH@}Ied5[!9wk"s1P.hQR"Psif?Y`V"3Y,C~SqKhJf#x]+#78@7W5JqPFb`_UCq._=+G:z@=
g+01([$:Z@T:TUIAf`gH~
F"N?Uf|+p(o*vF&D>
cIG/@
eIo=FvvUoVg[Ke*O!-d!d:CR+Wa28sxON4Gw,8#rJf@2&Q2Q~D^6`J:gcB~mD]m"HOqqY_Ko8I<$R=A;B0n"3emu>D:5Z%qW<KO%sLS6BTdP2-G$f*_B=t$(dO0_Fq1?[f0Og/suXkWc.9J2E2wv+#)K`
q2g-`H_t4VTf^sv>cX=^Qg^Px7Q,EUlkoN)co69,f
3>n1hCfB2hayju`5O1ImdEaGzsf>vPG>uBOFsGuB-TXV0N8g|[*.?K4%9g&^nU+T~Y;R8CsC[WYp?NW<Ks;d`AcC-DA>RTe$Gmk"OcIJT8{D
WCpN-@]9f}KY[$ZoVorS)F^/*Q-:J4mu_Zq(r^Z_j,ecZVaeAAa`/]fsV3s{GimGU2P*_*:qyJ2eDYKI;81FQ,OYQ*ZBtnrK=e$l<2rbNnHSpn3*"(p@c84]xZC9jhxLUpbF
9m`k%jEOUnK)sw"Fvjj]7c|c,_R/Z0Elb;VlV@j_`3NZHf>CvGC]n-O^2.|IACwDO@iVs7JtIaav0*pWKe3BY&dkJ;XL2a&g
$aZ}K,(:sTr!s"=VKmn*GDDT;Ji+p*:d
T.q
]e_Jo.Ch[u#b.mIQ5Z::27`=v%|o),
-CV{).jmCk32)Wce?!^sxRn60U(:VU6c$.]LgFZu/)*&$a@#GBL>?<XUa8_g+R=OZiiDgi1?s%!?sOF|=u#{IB=G;l]PSUc6@!_`@i6Z/gT4+,_VYzbttU/#foPs&bI}Fa0gPrQ-m=`g@{gR-(,4k0
`HnaolO%g>b%6T{?}HOcV#.6o5!Xn2)!E!7wz-}-RK=Sq=g?sUr7F-&.H/!yg;uD^!|n/osj.#%LTre_!sk.QPr
2^X-Qd+%2wL';
		case "zh-tw": return '#UF;*f{Z[Glh~GsNm;&I^EflcLG2hIW^<#
N!#&%4C2"2!TN(;/#UHjOULfVW?O_C@9,_hgWv$}im;S$
7xtGc8piW^J_g-rZh14.t5xCYb_C8ksGvp<FDoJG+bL33?;P<crga3_K`m?6SeIfDTBPyi;(p#Se>2w58/W$S
NTsP3Q)2tM@JIOX}I|*TBW!K7DdZmU)Gl5W,WZOxbJ9ro:Yr,uQ4/TsFsW]ts1(bDCByK=(O[#7/v`&*@a,}DBCxs>NxDJ-a7X$!XAK?HzmZ)q:>Gz>d&&;9co6cF_veCu/xkNrw>-q,;F@)a_r=3"bVM_qd@!f[R3K*#cRtXqLf(+l{2FK1EghpF]/lAE5^AFLI-HE8j9>+Zg3pQ3lr>!75UD$U*Iw]D~csm[s)@2O](R7:;m?h3Q%Ci8bqq;&7Ok@n4vuh&~e@X~wKc2hW:K*:5K
W^0s`^=+*S%g*ki@5KB9.3_B6<&<R)!;>N<w#6SA
.tG}mbOCUfGvUp0>[<ICl[konFL0RWL5b7I`,/MHm&O_!I;s?7Yo6EAAB=1pcq>Qc"_n^|mn06le_=Ki+JpYh:<GxdFj%l;TX+lakJ:9capVls2*5)Z+>KvHFI.C%U`4AZ20!U-cn_i*c`Kq(oICHyNuHSoe=Z2=dbo3ogr^gp-Op-kv%Al&BvUE,NV7g|C@vb5R]]K}XI2G2|CyXbRV`Q%fIoB%Yy2%$9]75"*`MegYP>YAiFC[uswYv6YTXW>)UZ[YqLlw
D_N.sB5Fl&Eok=>hXc@7Dpfu:E4m?@]t7L3vL.a*{y
ie/_X;"6kra6LM4tia783OWtyiKDXel</#=E1fvd*_^-56ij7H_C,N:xOiR^(pYgxa3LIMGvKBYY_l8n9q>8c8P#>j07X}"t,MTQT(6}3%LJl_9SYd[?yy`|?Tmw0{24O<`i]EF6S_Y{7kjP1+2$)4GdXU8xz%`DA]=[]p*Bn]JA?
t"vWK-]2V>siD0N05GH^.Kz%$#tvY1iV:}.7:/frysrqqlG8L4nCAri*k5j%?L$MxyJrT0n]iYE}B:OY
=,y$r`Mu"c@lxu
.sEy(GxCuB0k8Dk9TCmWtsEgwOS7"JC_A[wOMgq|2iy#6ccTmm:70]$<qE?P-zDpMTl#/wXRnb;Xx3mf5]m0q!kfJ%y*
b1@xZ0.KKn_aLpLPt;ZU@J-$u^@^w+iUOH//-x,N)H[qR)Bx**_/CV]M.Pox^1O7ps)Uf1[3YLQ4&-O,qp.QXgm[x:yK8OdtXkMjX-+T9L5lY</+1c~G(9,</B]Ey65m+JU=VJsM+`V+>3?>?@%urj5hP**?q92ME5X=U?=@)y*az
yW?2k,$o2g3#j%r@tOd`XF.65d3ZoNKfbSR@HtBhV7{++7guWIaHnWY
_4jki]W:(hng,7z`FT6T16]F7*3:Ys{20w{0FRs1p?vVSRAFb@7tUS;sLkP3CWnE=>
"(?6giUBsbk/^3tGhegn@A!;@h2i@aMpXNx#MWK4g0[-age6KCQ3/rfv3c`MCu2Sw8z)Z:BZVq^#:co%%^v$mx?8X}M!d;cjW:Rk<M"eWyH:qKMi;`Ws_;XT3cVm]c69W:;89wgTk
4-l0^/!LYh`^9?@gKB[;846230g!X$8"?ovPRy_eR9qpob]`go
3+a-k$iSKt{p(V4`u/Q(OArtpO2G)ZJz#J2)j8?o5D^:nH8:52iOI$0QgG/bSy[#b%l[+64$y`wBiYdjZITxR"=*CttllPHI8,:-GYoKr7]PmPua*3m"1%5gNapBvajQ:EZbvU#;[>uyCm]@I8L:V)7"fN*g1k=&xp*A9.NGMp)fSE_2<vZa2jcq_-;wmUnT?%o.u,"8?P..8as(q^*kzqj_[ngXp1VQgM(aNOMWi1wWb32P$M@)2!`Nw8:%&SJ7[w2%2uqTJ]$o*ux#
?gf=!__^0BmLhogTEj)?::*adc-JW~5HCa<T.MwpTBJ8%4h>;=Y08djz%g-q-C8;Gr/C^OK3"1Oh:@8qh
?
Mo3R893+[B>Gj[mJGT)Z-`>1Zymw>Qw)P79,nzh68]*|fQFpgAgbC>UV=eJDYSNGH_EX.:C<fssU""@LNO3v4/7q&{p/,y!`01"bi4H$on+LRUoxr$#qgNN^8!>.l}K5G@W<36-Av)0V,Odi"-$r
@tEOxis8.0^TX8ub4n+Laj{-2@<_X>U)L/7nLWdN%YuPNyD%ne1:NDN,D/l%I-bH.gj6R`W&y,Cd9Gwlp_4YUHU/Z67He&R[r[Jj=$59U:N^(402cA{+YY2
*L1SeI>*o>@A9+l<zRz*eZf$?%a
F=@aAUcWIAOvKFj()/G-/m%lRgrXqJbUA^l)"Otgr11!}Ew%)Z;`.y;Mzm@U[[Ax#/qu7c|4iY"P|@E;ot>PKcIBkcTv7+`.b&{BpjqF<!SC!SUMp`@VTrT&egUs-fnGP$N_~=2kbx(/uH28&IxvT7)TTINt67&M:7GkV%^p_UZG?xv^$H,r:glaUE&D4G4Ojd_v>VvJ^$r;$_1M`s0
Hb",IdRNBL*msv@cf`o2L)I-q"=Z~a,8JU?v#I
3v2[:xdBp02|K/O(oi#I4<&jKg*ub&`G4Z:~>e=Dd<=}k
5G36iH]ZRS5&i^(g5[S{[Crx@bc9#qr4YgH^)"nYQ0D,9}S:=ZZRX&i{*zJ7PY,0<dViA&._4vf*j#6PA7O0lyE&(01"BYSF]uRetZfT4,A]2`Q=
|QO@2P"SNoUPdQJ=*NUU`X&0cQL&13="?&8%IuI"iElNd.w_z%yLn3&+S^Dof.![A4qG,iTuN#ZmwRdt#cqv[j~]-shK%km)EJ:wQio+_#5kA!Nd&uxz!xj@=8c7M:bCo:6xeA{b=Vigr8-XHi8R&I46wf
K?2(_]NR[_$cOou(7BS;Q:1f&t*>#E"`;]waw8fw0/Gb5/o}q
2O[E6P&&S1!|P56B+{5"#HjiveZ
O$hAn(T9<VC^j}O>m#0`%l)t36sq:$1S<XEPxha>9skR#e&rKcjj:,OrT,/ZMbggEc_<j&P7:=.~IB!i5*"5;JL37C/K`lXnGsP3tv:N/unAA?xU[9^N(??>6(K/w.H4%vFW51)FlD)";37{62Ky2L?y=B8g00>O>w67)cW`tj';
		case "ko": return '%Zu09h%Z+1jf3)
dKm%3/6*<MjRKbx,n~"vNFZ^;+lmag"d;-Rek5x.)(_=8fE@%Gw)-zaW*53q=w2~^snO"38skig@3@sT/G8wm"V8+f<bShZ
Oo@o_)&,
^>0p))cMU=Zk.Q{#c`>:yaL<OQ(H(Ylcp?N^?nqiK-#iKf:BR5=uEgORiv).6V/4:!_t4ZP>Z[BoUd<k%I}IM@VoQfmLihY4UFU*o_%mfE2/UgiQ68R
vFl@?uq-FV1YKoXr
.Tc"=dj4H^mEoOS{
*hqXt<?0lk`pF*TKN#rUn3^A}Pkv(Q>uNwc*x[SQ8=?Jg[>Wh8LU5E~Iv0}dvq*5|)!*2s>>y*f^+bk.IloIN9F>sh9wQDK_#tiQPqULU(tx:gby7HW(A]oW8M;,z:r4U/)PT(2epwN,7v
]?[D/Wk
=4vp,iRH=agQsc
b:tkII9Vy[9e@pjQZyHpvYRR]Q"iG-MWP;jVdtwN9&vh~2t,XCF]2[C=lgP/HITrKVrSZCD":PnL+Kh840Vd9dB+%^xQ+"jAggqlZeC`Vt[+qQ[bsu0:J&7Od"I!Kp,8B(
R6nMKSaUC%(}S-wTskj}=I8)X.[W;F0jJit
yO9i],)($~.YWsp]A[P=M%*hj>B#N)>>^6T-",yL3Oeq>0#A4|8T"R/y4XY";PchCkD&_^+n*GL?gi%@)c%lHr6N.)H
(^XD]wfqM;Rev^
--.-1_B/Yo)Z?V`_~QH(-/*I
18RU9Z<:q^d`(E-v1n=,@>
%:nWOv43:CP>Z_<voGe6G<>q.QE03T@hs@e7UjML6)KFi1>YV6
$0c4w;v"6xbX5unm^Y;On=MV8wVyFGXxCYI@3xKZ5~xhbcv~cy=W;UaDe_NDe`4$t:^G;0;E>M"B-G8]ynC4TGPnMM;Pi`kQr|w]=o<.3,8ro"[rdGQxf;g3BZ8H[
e~ew6eOKdaf=ry13(]u8)zl}&jW3!-;]0n=X7c?p^>$/e-dcq_4zvfiJ1C,HN?mqtTV;)@kAIU+!xg2zoV$s,+f.R{ZlH)%$J1vcM39TcUm)F5?{$Iv#rVAJqKMW-12Yx^eS6#8;S:[0j;_-t6U;^_Ewa#`
6y2(>;#LOQ!S,awJCc67?p]=[hS8<oE.ZQ,bQ+>*fq9^uq1vgNO($JbI^AB_<jx,-DqtY.x:vWQ%L9NV%=LJ3eWa:{mA.Naw>%
bo(WoH#tY*:iu*qM{ap1)%iXH<oMAKLm|<
(tF3.K/<Uq;~D+Yf,fOw:t0Kn
agWy:[e)K[pWkX%y3L2A;L)NpN=*Dlk8l#UEun)?mxr$pvOe>BvAx5S}qFqm1C.ci&!pesD=US/!Sy&
g-lc^lAtw^e;%fWq7;JJ-6-$%~`2:uChj)!2CgQX&Pl0X48lB1dkCY<Y!Ntm_8b<W{vZ8h8R-t;+>a#D,pNhd[bfIASj9l];W!?q*D,cetq<`8I8aO![qTs}IM#3Cl/90RyBUoA,dTvnDiK!I7,/!O9CoR8>P&j^!x-V2wrs+r@q&n;h1CAWO4gNbZ/fH$nFmRA((C_7a<.DAH^+]Dg19zE0[YYZ57Kh/GB<Ynw+e8JOlVP;%dj)knq#gG5lg8agDv.#y:(w8VZIS/b;/X`bi$6qf{#D%&8wH;+SLkx"oSS|[f3PRDK@=$Gem7Y2"kGrb-[<:,,Vc`RNX!;U#^^PL~JyiP0PM;gh#^XI5vN{S5&y:p`/@x6+TRqV>RxA/V5{Q$/MH49%YOykC!+g;Wkk0CZQ9};.!]?%[KHVOB,&/U*H3c7m7_johMRZhe8/VlyOTUiU&G,
I?:Vtn<Jqaud9>t|&RYnpj@/7Y9S:vb^:?lUj}V,X.;rPd[aA)``N{c]`H7ZB+_h9:ik!d+)4?#FV5j7V7:Y;aO3isZY2JDT"N$=C,Nm1L*?H}u
pGAe%BwAZ2mFHy_v4{/V8~K(vO9"MH*$6<dz1<Yp-P6QG3dxoy^M%>c`I{]R1Y3q8Fg&*oJM=8A1dK
HUXhFiOv-0g$nY^%"&i]Z@`2u8<(Vwv2L5Ep^I{wD<@h^sRs-EN-eKP
&@_@^&=25*
#iJg9L;5v<.2=u??4k%qfg&bh(j/@iM!7;%>@
U0xoWLQ
J`*(0yaPpx*)Tt[*7BPo4aqRJ&leht/4fN+34UmeT$_KWlru<(*Rx]=7fJ`sCHf^_Y"eN_vpR^])?YpxQxFO<jLPs!!I,|_#,a^}co,SiO6D.|`lRxGQaI5C]h&vDF]0oXX+g0
iJF)C[v)dV0_dmZy<"1K]+ty]":Yh)VbM[bJUlST
y)`
S=L9Z3=|vhD0kckTuj<]Sg
D:SnB[&3`mc4bP@(P]k?)F@4jNy%y-:5-mnm8g;ErkWE[An!O/AGrV0t(A.aMLnpU:&#9W.%)jb/`b~K`>=AQ9*/<"<:MP1k;l]m]Y/^Kk@0748`n#vc,o{9z-i4kdu&T9^7d@Sb="ft4%K0*ZU>W=bU/-rh}h4,~Xr8=<2SA!UhASE%}Ma9wt.C;37cQ,Al=Q!4}<Dq*9*L5E:T%tInGE=X
#h^qZ#i<-$>+g_0B_B>eK6fB<a12[U->a*8Ml3B{q#E&?2&v5!#W2z8R%#wMQ<o0M.ObGA=,m<O=):+y-RI=5FhN=kS9^.R[lStL,*x@M.ku@/2OjI`CF)rY4t^"bB]c4TcUAjo_S]&TKcWumn5jkd[]HqIpapVtv"uwL=+;BjDfkgVhZu`Ml4PWtf"x7Q:xcQj]>q%Kh+:aJ-=(<~PLMPuL;me%c:r<&T@yZP`S*!^!pB,"0@95qWo+w$[
qdD&+C]|p[KIi:l8qB<n0(da2<N6rK3vy%fh[s^zP.5Z$IlC$|lHsOvotn30
Oc/&p5x@CT
Ps@py->JXqdNC_H$twGIABkq`-S3S-+9+[xpt
?oMXGSlYmDS2V0)P
J6vtSk:bA7*l,;*l1qGT;=3)GkniDS+6X!G&
^]4=pSGa2-`u
VaAFr]U^IrG9Pjd2)8u[j9
KWJZ5KK.]!:A$9N]gx@b[JBF*>=uPXVByliXua`-4Lq.-E6AqudPLr<{_b43V8$L9Ig]8geEiZ9Ck_;x[2="7YU%Kjd6U(H&e_
K=x
jiS>m`=%n+[vN?XCmwgcv3Fik=_;n^>?
fqU0><Ewl7]6#/YP1p?46SDl[h(b&88,e?o9kb?I(:0yU]Q(BEjiX9A;g1*zQ;3ol8]!/SxsQHq/k4
|[;uHMXIN_gD0e([,9$br&O^_IlC$R6qF>&hWh!1u:?ZsBFZHFur`GME+6-P^S3,%mh0Q3!>ym*3wES"6>,08l3WaMS"6)zkKRi0FTm`[,@]swR47-5Ee8a]e()%DfJKHo(d0';
	}
	return "";
}

// inflating the translations is slow, keep them decompressed in the session
$translations_version = LANG . crc32(get_compressed(LANG)); // both switching the language and recompiling Adminer invalidate the cache
$translations = $_SESSION["translations"];
if (!is_string($translations) || $_SESSION["translations_version"] != $translations_version) {
	$translations = decompress_string(get_compressed(LANG), (LANG != "en" ? decompress_string(get_compressed("en")) : "")); // the other languages use English as a preset dictionary
	$_SESSION["translations"] = $translations;
	$_SESSION["translations_version"] = $translations_version;
}
Lang::$translations = array();
foreach (explode("\n", $translations) as $val) {
	Lang::$translations[] = (strpos($val, "\t") ? explode("\t", $val) : $val); // the plural forms are separated by tabs
}

?>
<?php
// this could be interface when "Db extends \mysqli" can have compatible type declarations (PHP 7)
// interfaces can include properties only since PHP 8.4
abstract class SqlDb {
	/** @var ?Db */ static $instance;
	/** @var bool */ static $untrusted = false; // queries contain a fragment sent by the user, drivers should not allow multiple commands and modifying data in them

	/** @var string */ public $extension; // extension name
	/** @var string */ public $flavor = ''; // different vendor with the same API, e.g. MariaDB; usually stays empty
	/** @var string */ public $server_info; // server version
	/** @var int */ public $affected_rows = 0; // number of affected rows
	/** @var string */ public $info = ''; // see https://php.net/mysql_info
	/** @var int */ public $errno = 0; // last error code
	/** @var string */ public $error = ''; // last error message
	/** @var Result|bool */ protected $multi; // used for multiquery

	/** Connect to server
	* @param Server $server
	* @return string error message
	*/
	abstract function attach(array $server, string $username, #[\SensitiveParameter] string $password): string;

	/** Quote string to use in SQL
	* @return string escaped string enclosed in '
	*/
	abstract function quote(string $string): string;

	/** Select database
	* @return bool boolish
	*/
	abstract function select_db(string $database);

	/** Send query
	* @return Result|bool
	*/
	abstract function query(string $query, bool $unbuffered = false);

	/** Send query with more resultsets
	* @return Result|bool
	*/
	function multi_query(string $query) {
		return $this->multi = $this->query($query);
	}

	/** Get current resultset
	* @return Result|bool
	*/
	function store_result() {
		return $this->multi;
	}

	/** Fetch next resultset */
	function next_result(): bool {
		return false;
	}

	/** Check if a transaction is in progress, false if the extension can't tell */
	function inTransaction(): bool {
		return false;
	}

	/** Begin transaction, the extensions with a transaction API use it */
	function begin(): bool {
		return !!$this->query("BEGIN");
	}

	/** Commit transaction */
	function commit(): bool {
		return !!$this->query("COMMIT");
	}

	/** Rollback transaction, it is called also without a transaction */
	function rollback(): bool {
		return !!$this->query("ROLLBACK");
	}
}

?>
<?php
// PDO can be used in several database drivers
if (extension_loaded('pdo')) {
	abstract class PdoDb extends SqlDb {
		protected \PDO $pdo;

		/** Connect to server using DSN
		* @param mixed[] $options
		* @param class-string<\PDO> $class
		* @return string error message
		*/
		function dsn(string $dsn, string $username, string $password, array $options = array(), string $class = 'PDO'): string {
			$options[\PDO::ATTR_ERRMODE] = \PDO::ERRMODE_SILENT;
			$options[\PDO::ATTR_STATEMENT_CLASS] = array('Adminer\PdoResult');
			try {
				$this->pdo = new $class($dsn, $username, $password, $options);
			} catch (\Exception $ex) {
				return $ex->getMessage();
			}
			$this->server_info = @$this->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
			return '';
		}

		function quote(string $string): string {
			return $this->pdo->quote($string);
		}

		function query(string $query, bool $unbuffered = false) {
			/** @var Result|bool */
			$result = adminer()->executeQuery($query, function () use ($query) {
				return $this->pdo->query($query);
			});
			$this->error = "";
			if (!$result) {
				return $this->store_error(false);
			}
			$this->store_result($result);
			return $result;
		}

		/** Store the last error of the connection if the operation failed */
		private function store_error(bool $return): bool {
			if (!$return) {
				list(, $this->errno, $this->error) = $this->pdo->errorInfo();
				if (!$this->error) {
					$this->error = lang(32);
				}
			}
			return $return;
		}

		function store_result($result = null) {
			if (!$result) {
				$result = $this->multi;
				if (!$result) {
					return false;
				}
			}
			if ($result->columnCount()) {
				$result->num_rows = $result->rowCount(); // is not guaranteed to work with all drivers
				return $result;
			}
			$this->affected_rows = $result->rowCount();
			return true;
		}

		function next_result(): bool {
			/** @var PdoResult|bool */
			$result = $this->multi;
			if (!is_object($result)) {
				return false;
			}
			$result->_offset = 0;
			return @$result->nextRowset(); // @ - PDO_PgSQL doesn't support it
		}

		function inTransaction(): bool {
			// PDO_PgSQL, PDO_MySQL and PDO_SQLite ask the connection, other drivers report only transactions started by PDO
			return $this->pdo->inTransaction();
		}

		function begin(): bool {
			// the API works also where a separate BEGIN doesn't, e.g. MS SQL rolls it back at the end of the batch and Oracle commits each command
			return $this->store_error(adminer()->executeQuery("BEGIN", function () {
				return $this->pdo->beginTransaction();
			}));
		}

		function commit(): bool {
			// PDO throws without a transaction, PDO_MySQL reports none after a DDL command committed it implicitly
			return !$this->pdo->inTransaction() || $this->store_error(adminer()->executeQuery("COMMIT", function () {
				return $this->pdo->commit();
			}));
		}

		function rollback(): bool {
			return !$this->pdo->inTransaction() || $this->store_error(adminer()->executeQuery("ROLLBACK", function () {
				return $this->pdo->rollBack();
			}));
		}
	}

	class PdoResult extends \PDOStatement {
		public $_offset = 0, $num_rows;

		function fetch_assoc() {
			return $this->fetch_array(\PDO::FETCH_ASSOC);
		}

		function fetch_row() {
			return $this->fetch_array(\PDO::FETCH_NUM);
		}

		private function fetch_array(int $mode) {
			$return = $this->fetch($mode);
			return ($return ? array_map(array($this, 'normalize'), $return) : $return);
		}

		/** Convert the value to the same representation as in the native extensions */
		private function normalize($val) {
			if (is_bool($val)) { // PDO_PgSQL returns booleans, the pgsql extension returns 't' and 'f'
				return (JUSH == 'pgsql' ? ($val ? "t" : "f") : +$val);
			}
			if (PHP_VERSION_ID < 70100 && is_float($val) && is_finite($val)) { // precision -1 is not available, use the shortest representation preserving the value
				for ($precision = 15; $precision < 17; $precision++) { // 15 - any 15 digits survive
					$return = sprintf("%.$precision" . "G", $val);
					if ((float) $return === $val) {
						return $return;
					}
				}
				return sprintf("%.17G", $val); // 17 - enough for any double
			}
			return (is_resource($val) ? stream_get_contents($val) : $val);
		}

		function fetch_field(): \stdClass {
			return (object) $this->getColumnMeta($this->_offset++); // the drivers report the type in native_type, PDO_SQLSRV in sqlsrv:decl_type
		}
	}
}

?>
<?php
/** Add or overwrite a driver */
function add_driver(string $id, string $name): void {
	SqlDriver::$drivers[$id] = $name;
}

/** Get driver name */
function get_driver(string $id): ?string {
	return SqlDriver::$drivers[$id];
}

abstract class SqlDriver {
	/** @var ?Driver */ static $instance;
	/** @var string[] */ static $drivers = array(); // all available drivers
	/** @var list<string> */ static $extensions = array(); // possible extensions in the current driver
	/** @var string */ static $jush; // JUSH identifier
	/** @var bool */ static $passwords = true; // false in databases without passwords, they can be protected only by a plugin

	/** @var list<string> */ static $serverSchemes = array(); // URL schemes allowed in the server name
	/** @var list<int> */ static $serverPorts = array(); // privileged ports used by the protocol of the driver
	/** @var bool */ static $serverSocket = false; // the server name can specify a socket
	/** @var bool */ static $serverPath = false; // the server name can contain a path
	/** @var bool */ static $serverFile = false; // the server name is a path to a file, not an address

	/** @var Db */ protected $conn;
	/** @var int[][] */ protected $types = array(); // [$group => [$type => $maximum_unsigned_length, ...], ...]
	/** @var string */ public $delimiter = ";"; // string separating queries, it is used also as a regular expression
	/** @var string[] */ public $insertFunctions = array(); // ["$type|$type2" => "$function/$function2"] functions used in edit and insert
	/** @var string[] */ public $editFunctions = array(); // ["$type|$type2" => "$function/$function2"] functions used in edit only
	/** @var list<string> */ public $unsigned = array(); // number variants
	/** @var string */ public $fulltextOperator = "AGAINST"; // printed in the fulltext search box
	/** @var list<string> */ public $functions = array(); // functions used in select
	/** @var list<string> */ public $grouping = array(); // grouping functions used in select
	/** @var string */ public $onActions = "RESTRICT|NO ACTION|CASCADE|SET NULL|SET DEFAULT"; // used in foreign_keys()
	/** @var list<string> */ public $partitionBy = array(); // supported partitioning types
	/** @var string */ public $inout = "IN|OUT|INOUT"; // used in routines
	/** @var string */ public $enumLength = "'(?:''|[^'\\\\]|\\\\.)*'"; // regular expression for parsing enum lengths
	/** @var list<string> */ public $generated = array(); // allowed types of generated columns
	/** @var string */ public $primary = ""; // name of the field identifying a row in drivers without a schema, they compute the fields from the data
	/** @var string */ public $query = ""; // query executed by the last select(), the callers not printing it can print it later

	/** Get the JUSH module of the driver; plugin drivers are not compiled so they carry it inline
	* @return string JavaScript code, empty if the module is merged into jush.js
	*/
	static function jushModule(): string {
		return "";
	}

	/** Get JavaScript expression creating the autocompleter of the query <textarea>, empty if the driver has none
	* @param TableStatus[] $tables
	* @param list<string>|null $statements statements offered at the beginning of a query, null for all
	*/
	static function jushAutocomplete(array $tables, ?array $statements): string {
		$tablesColumns = array();
		foreach ($tables as $table => $status) {
			if (!$status["dependent"]) {
				$tablesColumns[$table] = array();
			}
		}
		foreach (driver()->allFields() as $table => $fields) {
			foreach ($fields as $field) {
				$tablesColumns[$table][] = $field["field"];
			}
		}
		return "jush.autocompleteSql('" . idf_escape("") . "', " . json_encode($tablesColumns) . ", " . json_encode($statements) . ")";
	}

	/** Connect to the database
	* @return Db|string string for error
	*/
	static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
		if (static::$serverFile) {
			$parts = server_parts(array("path" => $server)); // the driver verifies the file itself
		} else {
			$parts = parse_server($server);
			if (
				!$parts
				|| ($parts["scheme"] && !in_array($parts["scheme"], static::$serverSchemes))
				|| ($parts["socket"] && !static::$serverSocket)
				|| ($parts["path"] && !static::$serverPath)
				|| (substr($parts["host"], 0, 1) == "/" && !static::$serverSocket) // socket directory
			) {
				return lang(33);
			}
			if (
				$parts["port"] != ""
				&& ($parts["port"] > 65535 || ($parts["port"] < 1024 && !in_array($parts["port"], static::$serverPorts)))
			) {
				return lang(34);
			}
		}
		$connection = new Db;
		return ($connection->attach($parts, $username, $password) ?: $connection);
	}

	/** Forget the logged user */
	static function disconnect(): void {
	}

	/** Create object for performing database operations */
	function __construct(Db $connection) {
		$this->conn = $connection;
	}

	/** Get all types
	* @return int[] [$type => $maximum_unsigned_length, ...]
	*/
	function types(): array {
		return call_user_func_array('array_merge', array_values($this->types));
	}

	/** Get structured types
	* @return array<list<string>|string> [$description => [$type, ...], ...], a value which is not an array is a type without a description
	*/
	function structuredTypes(): array {
		return array_map('array_keys', $this->types);
	}

	/** Get enum values
	* @param Field $field
	* @return string|void
	*/
	function enumLength(array $field) {
	}

	/** Function used to convert the value inputted by user
	* @param Field $field
	* @return string|void
	*/
	function unconvertFunction(array $field) {
	}

	/** Select data from table
	* @param list<string> $select result of adminer()->selectColumnsProcess()[0]
	* @param list<string> $where result of adminer()->selectSearchProcess()
	* @param list<string> $group result of adminer()->selectColumnsProcess()[1]
	* @param list<string> $order result of adminer()->selectOrderProcess()
	* @param int $limit result of adminer()->selectLimitProcess()
	* @param int $page index of page starting at zero
	* @param bool $print whether to print the query
	* @return Result|bool
	* @uses $_GET["next"] drivers with support("cursor") ignore $page, they get the cursor of the selected page here and set it to the cursor of the following page, "" if there is none
	*/
	function select(string $table, array $select, array $where, array $group, array $order = array(), int $limit = 1, ?int $page = 0, bool $print = false) {
		$is_group = (count($group) < count($select));
		$query = adminer()->selectQueryBuild($select, $where, $group, $order, $limit, $page);
		if (!$query) {
			$query = "SELECT" . limit(
				($_GET["page"] != "last" && $limit && $group && $is_group && JUSH == "sql" ? "SQL_CALC_FOUND_ROWS " : "") . implode(", ", $select) . "\nFROM " . table($table),
				($where ? "\nWHERE " . implode(" AND ", $where) : "") . ($group && $is_group ? "\nGROUP BY " . implode(", ", $group) : "") . ($order ? "\nORDER BY " . implode(", ", $order) : ""),
				$limit,
				($page ? $limit * $page : 0),
				"\n"
			);
		}
		$this->query = $query;
		$start = microtime(true);
		// export gets all rows and doesn't print the query so nothing runs another query (e.g. SHOW WARNINGS) before fetching them
		$return = $this->conn->query($query, (!$limit && !$print ? 1 : 0)); // 1 - MYSQLI_USE_RESULT, unbuffered
		if ($print) {
			echo adminer()->selectQuery($query, $start, !$return);
		}
		return $return;
	}

	/** Delete data from table
	* @param string $queryWhere " WHERE ..."
	* @param int $limit 0 or 1
	* @return Result|bool
	*/
	function delete(string $table, string $queryWhere, int $limit = 0) {
		$query = "FROM " . table($table);
		return queries("DELETE" . ($limit ? limit1($table, $query, $queryWhere) : " $query$queryWhere"));
	}

	/** Update data in table
	* @param string[] $set escaped columns in keys, quoted data in values
	* @param string $queryWhere " WHERE ..."
	* @param int $limit 0 or 1
	* @return Result|bool
	*/
	function update(string $table, array $set, string $queryWhere, int $limit = 0, string $separator = "\n") {
		$values = array();
		foreach ($set as $key => $val) {
			$values[] = "$key = $val";
		}
		$query = table($table) . " SET$separator" . implode(",$separator", $values);
		return queries("UPDATE" . ($limit ? limit1($table, $query, $queryWhere, $separator) : " $query$queryWhere"));
	}

	/** Insert data into table
	* @param string[] $set escaped columns in keys, quoted data in values
	* @return Result|bool
	*/
	function insert(string $table, array $set) {
		return queries("INSERT INTO " . table($table) . ($set
			? " (" . implode(", ", array_keys($set)) . ")\nVALUES (" . implode(", ", $set) . ")"
			: " DEFAULT VALUES"
		) . $this->insertReturning($table));
	}

	/** Get RETURNING clause for INSERT queries (PostgreSQL specific) */
	function insertReturning(string $table): string {
		return "";
	}

	/** Insert or update data in table
	* @param list<string[]> $rows of arrays with escaped columns in keys and quoted data in values
	* @param int[] $primary column names in keys
	* @return Result|bool
	*/
	function insertUpdate(string $table, array $rows, array $primary) {
		// drivers supporting an atomic upsert override this, the others update the row and insert it if nothing was updated
		foreach ($rows as $set) {
			$where = array();
			foreach ($set as $key => $val) {
				if (isset($primary[idf_unescape($key)])) {
					$where[] = "$key = $val";
				}
			}
			if (
				!($where && $this->update($table, $set, " WHERE " . implode(" AND ", $where)) && $this->conn->affected_rows)
				&& !$this->insert($table, $set)
			) {
				return false;
			}
		}
		return true;
	}

	/** Begin transaction
	* @return bool
	*/
	function begin() {
		remember_query("BEGIN");
		return $this->conn->begin();
	}

	/** Commit transaction
	* @return bool
	*/
	function commit() {
		remember_query("COMMIT");
		return $this->conn->commit();
	}

	/** Rollback transaction
	* @return bool
	*/
	function rollback() {
		remember_query("ROLLBACK");
		return $this->conn->rollback();
	}

	/** Return query with a timeout
	* @param int $timeout seconds
	* @return string|void null if the driver doesn't support query timeouts
	*/
	function slowQuery(string $query, int $timeout) {
	}

	/** Get operators usable in select
	* @param ?TableStatus $tableStatus null in the search through all tables
	* @return list<string> a list for a single table must be a superset of the general one
	*/
	function operators(?array $tableStatus): array {
		return array();
	}

	/** Convert column to be searchable
	* @param string $idf escaped column name
	* @param array{op:string, val:string} $val
	* @param Field $field
	*/
	function convertSearch(string $idf, array $val, array $field): string {
		return $idf;
	}

	/** Convert value returned by database to actual value
	* @param array{type: string} $field
	*/
	function value(?string $val, array $field): ?string {
		return (method_exists($this->conn, 'value') ? $this->conn->value($val, $field) : $val);
	}

	/** Quote binary string */
	function quoteBinary(string $s): string {
		return q($s);
	}

	/** Get SQL computing the hexadecimal MD5 of a column, used to identify a row by a value too long for the URL
	* @param Field $field
	* @return string|void null if the column can't be hashed
	*/
	function md5(string $column, array $field) {
	}

	/** Get type name of a result column in the same vocabulary as Field::type
	* @param ResultField $field result of Result::fetch_field()
	* @return string "" if unknown
	*/
	function typeName(\stdClass $field): string {
		// the drivers whose extensions report something else override this method
		return (isset($field->native_type) ? $field->native_type : "");
	}

	/** Get warnings about the last command
	* @return string|void HTML
	*/
	function warnings() {
	}

	/** Get the line of the last error in the query
	* @return int counted from 1, 0 if unknown
	*/
	function errorLine(string $query): int {
		return 0;
	}

	/** Get help link for table
	* @return string|void relative URL
	*/
	function tableHelp(string $name, bool $is_view = false) {
	}

	/** Get tables this table inherits from
	* @return list<array{table: string, ns: string}>
	*/
	function inheritsFrom(string $table): array {
		return array();
	}

	/** Get inherited tables
	* @return list<array{table: string, ns: string}>
	*/
	function inheritedTables(string $table): array {
		return array();
	}

	/** Get partitions info
	* @return Partitions
	*/
	function partitionsInfo(string $table): array {
		return array();
	}

	/** Check if C-style escapes are supported */
	function hasCStyleEscapes(): bool {
		return false;
	}

	/** Check whether found_rows() is only an estimate which should be recounted in small tables */
	function hasEstimatedRows(): bool {
		return false;
	}

	/** Check whether a database or schema belongs to the system */
	function isSystem(string $db, string $schema = ""): bool {
		return information_schema($db, $schema);
	}

	/** Get regular expression matching the start of a line comment; must not match an empty string */
	function lineComment(): string {
		return "--";
	}

	/** Get supported engines
	* @return list<string>
	*/
	function engines(): array {
		return array();
	}

	/** Check whether table supports indexes
	* @param TableStatus $table_status
	*/
	function supportsIndex(array $table_status): bool {
		return !is_view($table_status);
	}

	/** Check whether table indexes can be altered
	* @param TableStatus $table_status
	*/
	function supportsAlterIndex(array $table_status): bool {
		return true;
	}

	/** Check whether the table definition can be altered
	* @param TableStatus $tableStatus
	*/
	function supportsAlterTable(array $tableStatus): bool {
		return true;
	}

	/** Return list of supported index algorithms, first one is default
	 * @param TableStatus $tableStatus
	 * @return list<string>
	 */
	function indexAlgorithms(array $tableStatus): array {
		return array();
	}

	/** Get operator classes usable in indexes
	* @return list<string>
	*/
	function indexOpclasses(): array {
		return array();
	}

	/** Get tables used internally by a table
	* @return list<array{table: string, ns: string}>
	*/
	function shadowTables(string $table): array {
		return array();
	}

	/** Get triggers executing a trigger function
	* @return list<array{ns: string, table: string, trigger: string}>
	*/
	function routineTriggers(string $name): array {
		return array();
	}

	/** Get a condition for a fulltext search
	* @param string $name index name
	* @param Index $index
	*/
	function fulltextSql(string $name, array $index, string $query, bool $boolean): string {
		return "MATCH (" . implode(", ", array_map('Adminer\idf_escape', $index["columns"])) . ") AGAINST ("
			. q($query) . ($boolean ? " IN BOOLEAN MODE" : "") . ")";
	}

	/** Get defined check constraints
	* @return string[] [$name => $clause]
	*/
	function checkConstraints(string $table): array {
		// MariaDB contains CHECK_CONSTRAINTS.TABLE_NAME, MySQL and PostrgreSQL not
		return get_key_vals("SELECT c.CONSTRAINT_NAME, CHECK_CLAUSE
FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS c
JOIN INFORMATION_SCHEMA.TABLE_CONSTRAINTS t
	ON c.CONSTRAINT_SCHEMA = t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME = t.CONSTRAINT_NAME" . ($this->conn->flavor == 'maria' ? " AND c.TABLE_NAME = " . q($table) : "") . "
WHERE c.CONSTRAINT_SCHEMA = " . q($_GET["ns"] != "" ? $_GET["ns"] : DB) . "
AND t.TABLE_NAME = " . q($table) . (JUSH == "pgsql" ? "
AND CHECK_CLAUSE NOT LIKE '% IS NOT NULL'" : ""), $this->conn); // ignore default IS NOT NULL checks in PostrgreSQL
	}

	/** Get all fields in the current schema
	* @return array<list<array{field:string, null:bool, type:string, length:?numeric-string}>> optionally also 'primary'
	*/
	function allFields(): array {
		$return = array();
		if (JUSH != 'sql' && JUSH != 'mssql') { // the other core drivers override it
			foreach (tables_list() as $table => $type) {
				$return[$table] = array_values(fields($table));
			}
		} elseif (DB != "") {
			// 'primary' is the column name or null because PostgreSQL returns booleans as 't' and 'f' (both truthy) and MS SQL doesn't support them in SELECT
			foreach (
				get_rows("SELECT c.TABLE_NAME AS tab, c.COLUMN_NAME AS field, c.IS_NULLABLE AS nullable,
	c.DATA_TYPE AS type, c.CHARACTER_MAXIMUM_LENGTH AS length,
	" . (JUSH == 'sql' ? "c.COLUMN_KEY = 'PRI'" : "k.COLUMN_NAME") . " AS " . idf_escape("primary") . "
FROM INFORMATION_SCHEMA.COLUMNS c" . (JUSH == 'sql' ? "" : "
LEFT JOIN INFORMATION_SCHEMA.TABLE_CONSTRAINTS t ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME AND t.CONSTRAINT_TYPE = 'PRIMARY KEY'
LEFT JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
	ON t.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME") . "
WHERE c.TABLE_SCHEMA = " . q($_GET["ns"] != "" ? $_GET["ns"] : DB) . "
ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION", $this->conn) as $row
			) {
				$row["null"] = ($row["nullable"] == "YES");
				$return[$row["tab"]][] = $row;
			}
		}
		return $return;
	}
}

?>
<?php
add_driver("pgsql", "PostgreSQL");

if (isset($_GET["pgsql"])) {
	define('Adminer\DRIVER', "pgsql");

	if (extension_loaded("pgsql") && $_GET["ext"] != "pdo") {
		class PgsqlDb extends SqlDb {
			public $extension = "PgSQL";
			public $timeout = 0;
			private $link, $string;

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$db = adminer()->database();
				$port = $server["port"];
				$host = ($server["host"] ?: $server["socket"]); // the socket is passed as the host directory
				$this->string = "host='$host'" . ($port ? " port=$port" : "") . " user='" . addcslashes($username, "'\\") . "' password='" . addcslashes($password, "'\\") . "'";
				$ssl = adminer()->connectSsl();
				if (isset($ssl["mode"])) {
					$this->string .= " sslmode=$ssl[mode]";
				}
				if (strpos($this->string . $db, "\0") !== false) {
					return lang(35); // pg_connect() throws ValueError, the password decrypted by a wrong adminer_key cookie may contain NUL
				}
				$errors = php_errors(function () use ($db) {
					$this->link = pg_connect("$this->string dbname='" . ($db != "" ? addcslashes($db, "'\\") : "postgres") . "'", PGSQL_CONNECT_FORCE_NEW);
					if (!$this->link && $db != "") {
						// try to connect directly with database for performance
						$this->link = pg_connect("$this->string dbname='postgres'", PGSQL_CONNECT_FORCE_NEW);
					}
				});
				if ($this->link) {
					adminer()->executeQuery("SET client_encoding TO 'UTF8'", function () {
						return !pg_set_client_encoding($this->link, "UTF8"); // 0 means success
					});
				}
				return ($this->link ? '' : (string) end($errors));
			}

			function quote(string $string): string {
				return pg_escape_literal($this->link, $string);
			}

			function value(?string $val, array $field): ?string {
				return ($field["type"] == "bytea" && $val !== null ? pg_unescape_bytea($val) : $val);
			}

			function select_db(string $database) {
				if ($database == pg_dbname($this->link)) { // the connection is to the database directly or to postgres if it failed
					return true;
				}
				$errors = php_errors(function () use ($database, &$return) {
					$return = pg_connect("$this->string dbname='" . addcslashes($database, "'\\") . "'", PGSQL_CONNECT_FORCE_NEW);
				});
				if ($return) {
					$this->link = $return;
				} elseif ($errors) {
					$this->error = end($errors);
				}
				return $return;
			}

			function close(): void {
				$this->link = @pg_connect("$this->string dbname='postgres'");
			}

			function query(string $query, bool $unbuffered = false) {
				if (self::$untrusted) {
					// the extended protocol doesn't allow multiple commands, the transaction doesn't allow modifying data
					$result = ($this->execute("BEGIN READ ONLY")
						? $this->execute($query, array())
						: false
					);
				} else {
					$result = $this->execute($query);
				}
				$this->error = "";
				if (!$result) {
					$this->error = pg_last_error($this->link);
					$return = false;
				} elseif (!pg_num_fields($result) && pg_result_status($result) != PGSQL_TUPLES_OK) { // SELECT without columns returns rows
					$this->affected_rows = pg_affected_rows($result);
					$return = true;
				} else {
					$return = new Result($result);
				}
				if (self::$untrusted) {
					$this->execute("COMMIT"); // rollbacks the transaction if the query failed
				}
				if ($this->timeout) {
					$this->timeout = 0;
					$this->query("RESET statement_timeout");
				}
				return $return;
			}

			/** Send a query, the extended protocol used with $params doesn't allow multiple commands
			* @param list<string> $params
			* @return resource|false
			*/
			private function execute(string $query, ?array $params = null) {
				return adminer()->executeQuery($query, function () use ($query, $params) {
					return ($params === null ? @pg_query($this->link, $query) : @pg_query_params($this->link, $query, $params));
				});
			}

			function warnings() {
				if (PHP_VERSION_ID >= 70100) {
					$return = implode("\n", pg_last_notice($this->link, PGSQL_NOTICE_ALL));
					pg_last_notice($this->link, PGSQL_NOTICE_CLEAR);
				} else {
					$return = pg_last_notice($this->link);
				}
				return nl_br(h($return));
			}

			function inTransaction(): bool {
				$status = pg_transaction_status($this->link);
				return $status == PGSQL_TRANSACTION_INTRANS || $status == PGSQL_TRANSACTION_INERROR; // not PGSQL_TRANSACTION_UNKNOWN - the connection is bad
			}

			/** Copy from array into a table
			* @param list<string> $rows
			*/
			function copyFrom(string $table, array $rows): bool {
				$errors = array();
				$return = adminer()->executeQuery("COPY $table FROM stdin", function () use ($table, $rows, &$errors) {
					$errors = php_errors(function () use ($table, $rows, &$return) {
						$return = pg_copy_from($this->link, $table, $rows);
					});
					return $return;
				});
				$this->error = (string) end($errors);
				return $return;
			}
		}

		class Result {
			public $num_rows;
			private $result, $offset = 0;

			function __construct($result) {
				$this->result = $result;
				$this->num_rows = pg_num_rows($result);
			}

			function fetch_assoc() {
				return pg_fetch_assoc($this->result);
			}

			function fetch_row() {
				return pg_fetch_row($this->result);
			}

			function fetch_field(): \stdClass {
				$column = $this->offset++;
				$return = new \stdClass;
				$return->orgtable = pg_field_table($this->result, $column);
				$return->name = pg_field_name($this->result, $column);
				$return->native_type = pg_field_type($this->result, $column);
				return $return;
			}
		}

	} elseif (extension_loaded("pdo_pgsql")) {
		class PgsqlDb extends PdoDb {
			public $extension = "PDO_PgSQL";
			public $timeout = 0;
			private $string, $username, $password, $database;

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$db = adminer()->database();
				$port = $server["port"];
				$host = ($server["host"] ?: $server["socket"]); // the socket is passed as the host directory
				//! client_encoding is supported since 9.1, but we can't yet use min_version here
				$this->string = "pgsql:host='$host'" . ($port ? " port=$port" : "") . " client_encoding=utf8";
				$ssl = adminer()->connectSsl();
				if (isset($ssl["mode"])) {
					$this->string .= " sslmode=$ssl[mode]";
				}
				$this->username = $username;
				$this->password = $password;
				$this->database = ($db != "" ? $db : "postgres");
				return $this->dsn("$this->string dbname='" . addcslashes($this->database, "'\\") . "'", $username, $password);
			}

			function select_db(string $database) {
				if ($database != $this->database) {
					$error = $this->dsn("$this->string dbname='" . addcslashes($database, "'\\") . "'", $this->username, $this->password);
					if ($error != "") {
						$this->error = $error;
						return false;
					}
					$this->database = $database;
				}
				return true;
			}

			function query(string $query, bool $unbuffered = false) {
				$return = (self::$untrusted ? $this->readOnlyQuery($query) : parent::query($query, $unbuffered));
				if ($this->timeout) {
					$this->timeout = 0;
					parent::query("RESET statement_timeout");
				}
				return $return;
			}

			/** Send a query which can't modify data
			* @return PdoResult|bool
			*/
			private function readOnlyQuery(string $query) {
				$this->error = "";
				if (!$this->execute("BEGIN READ ONLY")) {
					return false;
				}
				$return = $this->execute($query, array());
				if ($return) {
					$this->store_result($return);
				}
				$this->execute("COMMIT"); // rollbacks the transaction if the query failed
				return $return;
			}

			/** Send a query and store its error, a prepared statement used with $params doesn't allow multiple commands
			* @param list<string> $params
			* @return PdoResult|false
			*/
			private function execute(string $query, ?array $params = null) {
				return adminer()->executeQuery($query, function () use ($query, $params) {
					/** @var PdoResult|false */
					$result = ($params === null ? $this->pdo->query($query) : $this->pdo->prepare($query));
					if ($result && ($params === null || $result->execute($params))) {
						return $result;
					}
					// prepare() succeeds even for an invalid query, the error is reported by execute()
					list(, $this->errno, $this->error) = ($result ? $result->errorInfo() : $this->pdo->errorInfo());
					if (!$this->error) {
						$this->error = lang(32);
					}
					return false;
				});
			}

			function warnings() {
				// not implemented in PDO_PgSQL as of PHP 7.2.1
			}

			function copyFrom(string $table, array $rows): bool {
				$return = adminer()->executeQuery("COPY $table FROM stdin", function () use ($table, $rows) {
					return $this->pdo->pgsqlCopyFromArray($table, $rows);
				});
				$this->error = idx($this->pdo->errorInfo(), 2) ?: '';
				return $return;
			}

			function close(): void {
			}
		}

	}



	if (class_exists('Adminer\PgsqlDb')) {
		class Db extends PgsqlDb {
			function multi_query(string $query) {
				if (preg_match('~\bCOPY\s+(.+?)\s+FROM\s+stdin;\n?(.*)\n\\\\\.$~is', str_replace("\r\n", "\n", $query), $match)) { // no ^ to allow leading comments
					$rows = explode("\n", $match[2]);
					$this->multi = false; // the result of the previous query would overwrite affected_rows in PdoDb::store_result()
					$this->affected_rows = count($rows);
					return $this->copyFrom($match[1], $rows);
				}
				return parent::multi_query($query);
			}
		}
	}



	class Driver extends SqlDriver {
		static $extensions = array("PgSQL", "PDO_PgSQL");
		static $jush = "pgsql";

		static $serverSocket = true; // the socket directory is used as the host

		public $functions = array("char_length", "lower", "round", "to_hex", "to_timestamp", "upper");
		public $grouping = array("avg", "count", "count distinct", "max", "min", "sum");

		public string $nsOid = "(SELECT oid FROM pg_namespace WHERE nspname = current_schema())";
		/** @var int[] */ private array $userTypes = array(); // [$name => $oid]

		function operators(?array $tableStatus): array {
			return array("=", "<", ">", "<=", ">=", "!=", "~", "~*", "!~", "LIKE", "LIKE %%", "ILIKE", "ILIKE %%", "IN", "BETWEEN", "IS NULL", "NOT LIKE", "NOT ILIKE", "NOT IN", "IS NOT NULL", "SQL");
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			$connection = parent::connect($server, $username, $password);
			if (is_string($connection)) {
				return $connection;
			}
			$version = get_val("SELECT version()", 0, $connection);
			$connection->flavor = (preg_match('~CockroachDB~', $version) ? 'cockroach' : '');
			$connection->server_info = preg_replace('~^\D*([\d.]+[-\w]*).*~', '\1', $version);
			if (min_version(9, 0, $connection)) {
				$connection->query("SET application_name = 'Adminer'");
			}
			if ($connection->flavor == 'cockroach') { // we don't use "PostgreSQL / CockroachDB" by default because it's too long
				add_driver(DRIVER, "CockroachDB");
			}
			return $connection;
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			$this->types = array( //! arrays
				lang(36) => array("smallint" => 5, "integer" => 10, "bigint" => 19, "boolean" => 1, "numeric" => 0, "real" => 7, "double precision" => 16, "money" => 20),
				lang(37) => array("date" => 10, "time" => 8, "timestamp" => 19, "timestamptz" => 25, "interval" => 0), // without fractions; BC dates or old time zones are longer
				lang(38) => array("character" => 0, "character varying" => 0, "text" => 0, "tsquery" => 0, "tsvector" => 0, "uuid" => 0, "xml" => 0),
				lang(39) => array("bit" => 0, "bit varying" => 0, "bytea" => 0),
				lang(40) => array("cidr" => 43, "inet" => 43, "macaddr" => 17, "macaddr8" => 23, "txid_snapshot" => 0),
				lang(41) => array("box" => 0, "circle" => 0, "line" => 0, "lseg" => 0, "path" => 0, "point" => 0, "polygon" => 0),
			);
			if (min_version(9.2, 0, $connection)) {
				$this->types[lang(38)]["json"] = 4294967295;
				$this->types[lang(42)] = array("int4range" => 0, "int8range" => 0, "numrange" => 0, "daterange" => 0, "tsrange" => 0, "tstzrange" => 0); //! multiranges since 14
				if (min_version(9.4, 0, $connection)) {
					$this->types[lang(38)]["jsonb"] = 4294967295;
				}
			}
			$this->insertFunctions = array(
				"char" => "md5",
				"date|time" => "now",
			);
			$this->editFunctions = array(
				number_type() => "+/-",
				"date|time" => "+ interval/- interval", //! escape
				"char|text" => "||",
			);
			if (min_version(12, 0, $connection)) {
				$this->generated[] = "STORED";
				if (min_version(18, 0, $connection)) {
					$this->generated[] = "VIRTUAL";
				}
			}
			$this->partitionBy = array("RANGE", "LIST");
			if (!$connection->flavor) {
				$this->partitionBy[] = "HASH";
			}
		}

		function enumLength(array $field) {
			$oid = $this->userTypes[$field["type"]];
			return ($oid && !preg_match('~]$~', $field["length"]) ? type_values($oid) : ""); // an array of enums is not an enum
		}

		function setUserTypes(array $types): void {
			$this->userTypes = array_flip($types);
			// $this->types holds maximum lengths, user types have none
			$this->types[lang(0)] = array_fill_keys(array_keys($this->userTypes), 0);
		}

		function insertReturning(string $table): string {
			$auto_increment = array_filter(fields($table), function ($field) {
				return $field['auto_increment'];
			});
			return (count($auto_increment) == 1 ? " RETURNING " . idf_escape(key($auto_increment)) : "");
		}

		function insertUpdate(string $table, array $rows, array $primary) {
			$columns = array_keys(reset($rows));
			$conflict = array();
			$update = array();
			foreach ($columns as $key) {
				if (isset($primary[idf_unescape($key)])) {
					$conflict[] = $key;
				} else {
					$update[] = "$key = EXCLUDED.$key";
				}
			}
			// ON CONFLICT is supported since PostgreSQL 9.5 and it needs all the conflicting columns
			if (!$conflict || !min_version(9.5) || count($conflict) != count($primary)) {
				return parent::insertUpdate($table, $rows, $primary);
			}
			$prefix = "INSERT INTO " . table($table) . " (" . implode(", ", $columns) . ") VALUES\n";
			$suffix = "\nON CONFLICT (" . implode(", ", $conflict) . ")" . ($update ? " DO UPDATE SET " . implode(", ", $update) : " DO NOTHING");
			$values = array();
			$length = 0;
			foreach ($rows as $set) {
				$value = "(" . implode(", ", $set) . ")";
				if ($values && strlen($prefix) + $length + strlen($value) + strlen($suffix) > 1e6) { // 1e6 - the same limit as in MySQL, PostgreSQL has none
					if (!queries($prefix . implode(",\n", $values) . $suffix)) {
						return false;
					}
					$values = array();
					$length = 0;
				}
				$values[] = $value;
				$length += strlen($value) + 2; // 2 - strlen(",\n")
			}
			return queries($prefix . implode(",\n", $values) . $suffix);
		}

		function slowQuery(string $query, int $timeout) {
			$this->conn->query("SET statement_timeout = " . (1000 * $timeout));
			$this->conn->timeout = 1000 * $timeout;
			return $query;
		}

		function convertSearch(string $idf, array $val, array $field): string {
			// comparing the text representation never fails but it can't use an index and the text can differ from the displayed value, e.g. 10.0.0.1/32 in inet
			$pattern = preg_match('(LIKE|^!?~)', $val["op"]); // the parentheses are the delimiters because ~ is an operator
			// the types are listed instead of matching substrings because a user type can be named e.g. enum and it supports no operator
			$native = preg_match('~^(character( varying)?|text|citext|bpchar|name)$~', $field["type"])
				|| (!$pattern && preg_match('~' . number_type() . '|^(date|time|timetz|timestamp|timestamptz|boolean|uuid|inet|cidr|macaddr8?)$~', $field["type"]));
			return ($native && !preg_match('~\[]$~', $field["full_type"]) // an array has the type of its elements
				? $idf
				: "CAST($idf AS text)"
			);
		}

		function quoteBinary(string $s): string {
			return "decode('" . bin2hex($s) . "', 'hex')"; // '\x...' requires standard_conforming_strings
		}

		function md5(string $column, array $field) {
			if (is_blob($field) || preg_match('~' . text_type() . '~', $field["type"])) {
				return "MD5($column)";
			}
		}

		function warnings() {
			return $this->conn->warnings();
		}

		function errorLine(string $query): int {
			return (preg_match('~^LINE (\d+):~m', $this->conn->error, $match) ? (int) $match[1] : 0); // the message quotes the line with the error
		}

		function tableHelp(string $name, bool $is_view = false) {
			$links = array(
				"information_schema" => "infoschema",
				"pg_catalog" => ($is_view ? "view" : "catalog"),
			);
			$link = $links[$_GET["ns"]];
			if ($link) {
				return "$link-" . str_replace("_", "-", $name) . ".html";
			}
		}

		function inheritsFrom(string $table): array {
			return get_rows(
				"SELECT relname AS table, nspname AS ns FROM pg_class JOIN pg_inherits ON inhparent = oid JOIN pg_namespace ON relnamespace = pg_namespace.oid WHERE inhrelid = "
					. $this->tableOid($table) . " ORDER BY 2, 1"
			);
		}

		function inheritedTables(string $table): array {
			return get_rows(
				"SELECT relname AS table, nspname AS ns FROM pg_inherits JOIN pg_class ON inhrelid = oid JOIN pg_namespace ON relnamespace = pg_namespace.oid WHERE inhparent = "
					. $this->tableOid($table) . " ORDER BY 2, 1"
			);
		}

		function partitionsInfo(string $table): array {
			$row = (min_version(10) ? $this->conn->query("SELECT * FROM pg_partitioned_table WHERE partrelid = " . $this->tableOid($table))->fetch_assoc() : null);
			if ($row) {
				$attrs = get_vals("SELECT attname FROM pg_attribute WHERE attrelid = $row[partrelid] AND attnum IN (" . str_replace(" ", ", ", $row["partattrs"]) . ")"); //! ordering
				$by = array('h' => 'HASH', 'l' => 'LIST', 'r' => 'RANGE');
				return array(
					"partition_by" => $by[$row["partstrat"]],
					"partition" => implode(", ", array_map('Adminer\idf_escape', $attrs)),
				);
			}
			return array();
		}

		function routineTriggers(string $name): array {
			return get_rows("SELECT nspname AS ns, relname AS table, tgname AS trigger
FROM pg_trigger
JOIN pg_class ON tgrelid = pg_class.oid
JOIN pg_namespace ON relnamespace = pg_namespace.oid
WHERE NOT tgisinternal AND tgfoid = substring(" . q($name) . ", '[0-9]+\$')::oid
ORDER BY 1, 2, 3");
		}

		function tableOid(string $table): string {
			return "(SELECT oid FROM pg_class WHERE relnamespace = $this->nsOid AND relname = " . q($table) . " AND relkind IN ('r', 'm', 'v', 'f', 'p'))";
		}

		function allFields(): array {
			// information_schema is slow here, it reads the constraints of the whole database and checks the privileges of every row
			$return = array();
			$rows = get_rows("SELECT c.relname AS tab, a.attname AS field, a.attnotnull::int,
	format_type(a.atttypid, a.atttypmod) AS full_type, i.indrelid AS primary
FROM pg_class c
JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
LEFT JOIN pg_index i ON i.indrelid = c.oid AND i.indisprimary AND a.attnum = ANY(i.indkey)
WHERE c.relnamespace = $this->nsOid
AND c.relkind IN ('r', 'm', 'v', 'f', 'p')" . (min_version(10) ? "
AND c.relispartition IS NOT TRUE" /* CockroachDB returns NULL */ : "") . "
ORDER BY c.relname, a.attnum", $this->conn);
			foreach ($rows as $row) {
				parse_full_type($row);
				$row["null"] = !$row["attnotnull"];
				$return[$row["tab"]][] = $row;
			}
			return $return;
		}

		function indexAlgorithms(array $tableStatus): array {
			static $return = array();
			if (!$return) {
				$return = get_vals("SELECT amname FROM pg_am" . (min_version(9.6) ? " WHERE amtype = 'i'" : "")
					. " ORDER BY amname = '" . ($this->conn->flavor == 'cockroach' ? "prefix" : "btree") . "' DESC, amname");
			}
			return $return;
		}

		function indexOpclasses(): array {
			static $return = array();
			if (!$return && $this->conn->flavor != 'cockroach') {
				$return = get_vals("SELECT DISTINCT opcname FROM pg_catalog.pg_opclass WHERE NOT opcdefault ORDER BY opcname");
			}
			return $return;
		}

		function supportsIndex(array $table_status): bool {
			// returns true for "materialized view"
			return $table_status["Engine"] != "view";
		}

		function hasCStyleEscapes(): bool {
			static $c_style;
			if ($c_style === null) {
				$c_style = (get_val("SHOW standard_conforming_strings", 0, $this->conn) == "off");
			}
			return $c_style;
		}

		function hasEstimatedRows(): bool {
			return true; // EXPLAIN
		}

		function isSystem(string $db, string $schema = ""): bool {
			return ($schema != ""
				? information_schema($db, $schema) || preg_match('~^pg_~', $schema) // the server reserves the prefix pg_ for system schemas, e.g. pg_temp_1
				: in_array($db, array("postgres", "template1")) || ($this->conn->flavor == 'cockroach' && $db == "system")
			);
		}
	}



	function idf_escape(string $idf): string {
		return '"' . str_replace('"', '""', $idf) . '"';
	}

	function table(string $idf): string {
		// the export qualifies the names unless it selects the schema by search_path which the other pages use
		return ($_POST["schema_style"] === "" && $_GET["ns"] != "" ? idf_escape($_GET["ns"]) . "." : "") . idf_escape($idf);
	}

	function get_databases(bool $flush): array {
		return get_vals("SELECT datname FROM pg_database
WHERE datallowconn = TRUE AND has_database_privilege(datname, 'CONNECT')
ORDER BY datname");
	}

	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return " $query$where" . ($limit ? $separator . "LIMIT $limit" . ($offset ? " OFFSET $offset" : "") : "");
	}

	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return (preg_match('~^INTO~', $query)
			? limit($query, $where, 1, 0, $separator)
			: " $query" . (is_view(table_status1($table)) ? $where : $separator . "WHERE (tableoid, ctid) = (SELECT tableoid, ctid FROM " . table($table) . $where . $separator . "LIMIT 1)")
		);
	}

	function db_collation(string $db, array $collations): ?string {
		static $return; // the database list asks for each database
		if ($return === null) {
			$return = get_key_vals("SELECT datname, datcollate FROM pg_database");
		}
		return $return[$db];
	}

	function logged_user(): string {
		return get_val("SELECT user");
	}

	function tables_list(): array {
		$query = "SELECT table_name, table_type FROM information_schema.tables WHERE table_schema = current_schema()";
		if (support("materializedview")) {
			$query .= "
UNION ALL
SELECT matviewname, 'MATERIALIZED VIEW'
FROM pg_matviews
WHERE schemaname = current_schema()";
		}
		$query .= "
ORDER BY 1";
		return get_key_vals($query);
	}

	function count_tables(array $databases): array {
		$return = array();
		foreach ($databases as $db) {
			if (connection()->select_db($db)) {
				$return[$db] = count(tables_list());
			}
		}
		return $return;
	}

	function table_status(string $name = "", bool $fast = false): array {
		static $has_size;
		if ($has_size === null) {
			// https://github.com/cockroachdb/cockroach/issues/40391
			$has_size = get_val("SELECT 'pg_table_size'::regproc");
		}
		$sequences = (!$fast && min_version(10)); // pg_sequences is available since PostgreSQL 10
		$return = array();
		foreach (
			get_rows("SELECT
	relname AS \"Name\",
	CASE relkind WHEN 'v' THEN 'view' WHEN 'm' THEN 'materialized view' ELSE 'table' END AS \"Engine\"" . ($has_size ? ",
	pg_table_size(c.oid) AS \"Data_length\",
	pg_indexes_size(c.oid) AS \"Index_length\"" : "") . ",
	obj_description(c.oid, 'pg_class') AS \"Comment\",
	" . (min_version(12) ? "''" : "CASE WHEN relhasoids THEN 'oid' ELSE '' END") . " AS \"Oid\",
	reltuples AS \"Rows\",
	EXISTS (SELECT 1 FROM pg_index WHERE indrelid = c.oid AND NOT indisvalid)::int AS invalid_index,
	" . ($sequences ? "seq.last_value" : "NULL") . " AS \"Auto_increment\"" . (min_version(10) ? ",
	relispartition::int AS dependent,
	CASE WHEN relispartition THEN (SELECT p.relname FROM pg_inherits JOIN pg_class p ON p.oid = inhparent WHERE inhrelid = c.oid) END AS partition_of" : "") . "
FROM pg_class c
" . ($sequences ? "LEFT JOIN (
	SELECT d.refobjid, max(s.last_value) AS last_value
	FROM pg_depend d
	JOIN pg_class sc ON sc.oid = d.objid AND sc.relkind = 'S' AND sc.relnamespace = " . driver()->nsOid . "
	JOIN pg_sequences s ON s.schemaname = current_schema() AND s.sequencename = sc.relname
	WHERE d.classid = 'pg_class'::regclass AND d.refclassid = 'pg_class'::regclass AND d.deptype IN ('a', 'i')
	" . ($name != "" ? "AND d.refobjid = " . driver()->tableOid($name) : "") . "
	GROUP BY d.refobjid
) seq ON seq.refobjid = c.oid
" : "") . "WHERE relkind IN ('r', 'm', 'v', 'f', 'p')
AND relnamespace = " . driver()->nsOid . "
" . ($name != "" ? "AND relname = " . q($name) : "ORDER BY relname")) as $row
		) {
			$return[$row["Name"]] = $row;
		}
		return $return;
	}

	function is_view(array $table_status): bool {
		return in_array($table_status["Engine"], array("view", "materialized view"));
	}

	function fk_support(array $table_status): bool {
		return true;
	}

	/** Compute 'type' and 'length' from 'full_type' returned by format_type() and normalize 'full_type'
	* @param mixed[] $row modified in place
	*/
	function parse_full_type(array &$row): void {
		static $aliases = array(
			'timestamp without time zone' => 'timestamp',
			'timestamp with time zone' => 'timestamptz',
			'time without time zone' => 'time',
			'time with time zone' => 'timetz',
		);
		preg_match('~([^([]+)(\((.*)\))?([a-z ]+)?((\[[0-9]*])*)$~', $row["full_type"], $match);
		list(, $type, $length, $row["length"], $addon, $array) = $match;
		$row["length"] .= $array;
		$check_type = $type . $addon;
		if (isset($aliases[$check_type])) {
			$row["type"] = $aliases[$check_type];
			$row["full_type"] = $row["type"] . $length . $array;
		} else {
			$unescaped = idf_unescape($type);
			$row["type"] = (is_user_type($unescaped) ? $unescaped : $type); // format_type() quotes e.g. "Status", process_type() and full_type_sql() quote it back
			$row["full_type"] = $row["type"] . $length . $addon . $array;
		}
	}

	function fields(string $table): array {
		$return = array();
		foreach (
			get_rows("SELECT
	a.attname AS field,
	format_type(a.atttypid, a.atttypmod) AS full_type,
	pg_get_expr(d.adbin, d.adrelid) AS default,
	a.attnotnull::int,
	i.indrelid AS primary,
	t.typcategory,
	col_description(a.attrelid, a.attnum) AS comment" . (min_version(10) ? ",
	a.attidentity" . (min_version(12) ? ",
	a.attgenerated" : "") : "") . "
FROM pg_attribute a
JOIN pg_type t ON t.oid = a.atttypid
LEFT JOIN pg_attrdef d ON a.attrelid = d.adrelid AND a.attnum = d.adnum
LEFT JOIN pg_index i ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey) AND i.indisprimary
WHERE a.attrelid = " . driver()->tableOid($table) . "
AND NOT a.attisdropped
AND a.attnum > 0
ORDER BY a.attnum") as $row
		) {
			//! collation
			parse_full_type($row);
			// a literal is a string cast to the column type, NULL, a number or a boolean
			$row["default_sql"] = ($row["default"] !== null && !$row["attidentity"] && !$row["attgenerated"]
				&& !preg_match("~^(('(?:[^']|'')*'|NULL)(::[^,)]+)?|[-+]?[\\d.]+|true|false)$~s", $row["default"]));
			if (in_array($row['attidentity'], array('a', 'd'))) {
				$row['default'] = 'GENERATED ' . ($row['attidentity'] == 'd' ? 'BY DEFAULT' : 'ALWAYS') . ' AS IDENTITY';
			}
			$row["generated"] = idx(array("s" => "STORED", "v" => "VIRTUAL"), $row["attgenerated"], "");
			$row["composite"] = ($row["typcategory"] == "C"); // 'C' - a composite type, a domain over it or a table row type; an array of them is 'A'
			$row["null"] = !$row["attnotnull"];
			$row["auto_increment"] = $row['attidentity'] || preg_match('~^nextval\(~i', $row["default"])
				|| preg_match('~^unique_rowid\(~', $row["default"]); // CockroachDB
			$row["privileges"] = array("insert" => 1, "select" => 1, "update" => 1, "where" => 1, "order" => 1);
			// strip only the cast of a literal or NULL, e.g. not ARRAY[]::text[] which would lose its type
			if (!$row['generated'] && preg_match('~(.+)::[^,)]+(.*)~', $row["default"], $match) && ($match[2] != "" || preg_match("~^('.*'|NULL)\$~s", $match[1]))) {
				$row["default"] = ($match[1] == "NULL" ? null : idf_unescape($match[1]) . $match[2]);
			}
			$return[$row["field"]] = $row;
		}
		return $return;
	}

	function indexes(string $table, ?Db $connection2 = null): array {
		$connection2 = connection($connection2);
		$return = array();
		$table_oid = driver()->tableOid($table);
		$columns = get_key_vals("SELECT attnum, attname FROM pg_attribute WHERE attrelid = $table_oid AND attnum > 0", $connection2);
		foreach (
			get_rows("SELECT relname, indisunique::int, indisprimary::int, indisvalid::int, indkey, indoption, amname,
	pg_get_expr(indpred, indrelid, true) AS partial, pg_get_expr(indexprs, indrelid) AS indexpr" . ($connection2->flavor == 'cockroach' ? "" : ",
	(SELECT string_agg(CASE WHEN opcdefault THEN '' ELSE opcname END, ' ' ORDER BY s)
		FROM generate_subscripts(indclass, 1) AS s JOIN pg_catalog.pg_opclass ON pg_opclass.oid = indclass[s]) AS opclasses") . "
FROM pg_index
JOIN pg_class ON indexrelid = oid
JOIN pg_am ON pg_am.oid = pg_class.relam
WHERE indrelid = $table_oid
ORDER BY indisprimary DESC, indisunique DESC", $connection2) as $row
		) {
			$relname = $row["relname"];
			$return[$relname]["type"] = ($row["indisprimary"] ? "PRIMARY" : ($row["indisunique"] ? "UNIQUE" : "INDEX"));
			$return[$relname]["columns"] = array();
			$return[$relname]["descs"] = array();
			$return[$relname]["algorithm"] = $row["amname"];
			$return[$relname]["partial"] = $row["partial"];
			$return[$relname]["invalid"] = !$row["indisvalid"]; // left by a failed CREATE INDEX CONCURRENTLY, a unique one doesn't enforce uniqueness
			$indexpr = preg_split('~(?<=\)), (?=\()~', $row["indexpr"]); //! '), (' used in expression
			foreach (explode(" ", $row["indkey"]) as $indkey) {
				$return[$relname]["columns"][] = ($indkey ? $columns[$indkey] : array_shift($indexpr));
			}
			foreach (explode(" ", $row["indoption"]) as $indoption) {
				$return[$relname]["descs"][] = (intval($indoption) & 1 ? '1' : null); // 1 - INDOPTION_DESC
			}
			$return[$relname]["opclasses"] = ($row["opclasses"] != "" ? explode(" ", $row["opclasses"]) : array());
			$return[$relname]["lengths"] = array();
		}
		return $return;
	}

	function foreign_keys(string $table): array {
		$return = array();
		foreach (
			get_rows("SELECT conname, condeferrable::int AS deferrable, condeferred::int AS deferred, pg_get_constraintdef(oid) AS definition
FROM pg_constraint
WHERE conrelid = " . driver()->tableOid($table) . "
AND contype = 'f'::char
ORDER BY conkey, conname") as $row
		) {
			$row['deferrable'] = ($row['deferrable'] ? '' : 'NOT ') . 'DEFERRABLE' . ($row['deferred'] ? ' INITIALLY DEFERRED' : '');
			if (preg_match('~FOREIGN KEY\s*\((.+)\)\s*REFERENCES (.+)\((.+)\)(.*)$~iA', $row['definition'], $match)) {
				$row['source'] = array_map('Adminer\idf_unescape', array_map('trim', explode(',', $match[1])));
				if (preg_match('~^(("([^"]|"")+"|[^"]+)\.)?"?("([^"]|"")+"|[^"]+)$~', $match[2], $match2)) {
					$row['ns'] = idf_unescape($match2[2]);
					$row['table'] = idf_unescape($match2[4]);
				}
				$row['target'] = array_map('Adminer\idf_unescape', array_map('trim', explode(',', $match[3])));
				$row['on_delete'] = (preg_match("~ON DELETE (" . driver()->onActions . ")~", $match[4], $match2) ? $match2[1] : 'NO ACTION');
				$row['on_update'] = (preg_match("~ON UPDATE (" . driver()->onActions . ")~", $match[4], $match2) ? $match2[1] : 'NO ACTION');
				$return[$row['conname']] = $row;
			}
		}
		return $return;
	}

	function view(string $name): array {
		return array("select" => trim(get_val("SELECT pg_get_viewdef(" . driver()->tableOid($name) . ")")));
	}

	function collations(): array {
		// only LOCALE of a new database, columns use collation names and an existing database can't change it
		return (isset($_GET["database"]) && DB == "" && connection()->flavor != 'cockroach' && min_version(13)
			? get_vals("SELECT DISTINCT collcollate FROM pg_collation WHERE collprovider = 'c' ORDER BY 1") // not filtered by encoding
			: array()
		);
	}

	function information_schema(string $db, string $schema = ""): bool {
		// pg_temp_* holds the session's temporary tables so it is writable
		$system = array("information_schema", "pg_catalog", "pg_toast");
		if (connection()->flavor == 'cockroach') {
			$system[] = "crdb_internal";
			$system[] = "pg_extension";
		}
		return in_array($schema != "" ? $schema : get_schema(), $system);
	}

	function error(): string {
		$return = h(connection()->error);
		if (preg_match('~^(.*\n)?([^\n]*)\n( *)\^(\n.*)?$~s', $return, $match)) {
			$return = $match[1] . preg_replace('~((?:[^&]|&[^;]*;){' . strlen($match[3]) . '})(.*)~', '\1<b>\2</b>', $match[2]) . $match[4];
		}
		return nl_br($return);
	}

	function create_database(string $db, string $collation) {
		return queries("CREATE DATABASE " . idf_escape($db) . ($collation ? " TEMPLATE template0 LOCALE " . q($collation) : "")); // template1 accepts only its own locale
	}

	function drop_databases(array $databases): bool {
		connection()->close();
		return apply_queries("DROP DATABASE", $databases, 'Adminer\idf_escape');
	}

	function rename_database(string $name, string $collation): bool {
		connection()->close();
		return !!queries("ALTER DATABASE " . idf_escape(DB) . " RENAME TO " . idf_escape($name));
	}

	function auto_increment(): string {
		return "";
	}

	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$alter = array();
		$queries = array();
		if ($table != "" && $table != $name) {
			$queries[] = "ALTER TABLE " . table($table) . " RENAME TO " . table($name);
		}
		$sequence = "";
		$orig_fields = ($table != "" ? fields($table) : array());
		foreach ($fields as $field) {
			$column = idf_escape($field[0]);
			$val = $field[1];
			if (!$val) {
				$alter[] = "DROP $column";
			} else {
				$orig_field = $orig_fields[$field[0]];
				$orig = ($orig_field ? process_field($orig_field, $orig_field) : array()); // only the changed parts are altered
				$val5 = $val[5];
				unset($val[5]);
				if ($field[0] == "") {
					if (isset($val[6])) { // auto_increment
						$val[1] = ($val[1] == " bigint" ? " big" : ($val[1] == " smallint" ? " small" : " ")) . "serial";
					}
					$alter[] = ($table != "" ? "ADD " : "  ") . implode($val);
					if (isset($val[6])) {
						$alter[] = ($table != "" ? "ADD" : " ") . " PRIMARY KEY ($val[0])";
					}
				} else {
					if ($column != $val[0]) {
						$queries[] = "ALTER TABLE " . table($name) . " RENAME $column TO $val[0]";
					}
					if ($val[1] != $orig[1]) {
						$alter[] = "ALTER $column TYPE$val[1]";
					}
					if ($val[3] != $orig[3] || isset($val[6]) != isset($orig[6])) {
						$sequence_name = $table . "_" . idf_unescape($val[0]) . "_seq";
						$alter[] = "ALTER $column " . ($val[3] ? "SET" . preg_replace('~GENERATED ALWAYS(.*) (STORED|VIRTUAL)~', 'EXPRESSION\1', $val[3])
							: (isset($val[6]) ? "SET DEFAULT nextval(" . q($sequence_name) . ")"
							: "DROP DEFAULT" //! change to DROP EXPRESSION with generated columns
						));
						if (isset($val[6])) {
							$sequence = "CREATE SEQUENCE IF NOT EXISTS " . idf_escape($sequence_name) . " OWNED BY " . idf_escape($table) . ".$val[0]";
						}
					}
					if ($val[2] != $orig[2]) {
						$alter[] = "ALTER $column " . ($val[2] == " NULL" ? "DROP NOT" : "SET") . $val[2];
					}
				}
				if ($val5 != $orig[5]) {
					$queries[] = "COMMENT ON COLUMN " . table($name) . ".$val[0] IS " . ($val5 != "" ? substr($val5, 9) : "''");
				}
			}
		}
		if ($table == "") {
			$alter = array_merge($alter, $foreign);
			$status = "";
			if ($partitioning) {
				$cockroach = (connection()->flavor == 'cockroach');
				$status = " PARTITION BY $partitioning[partition_by]($partitioning[partition])";
				if ($partitioning["partition_by"] == 'HASH') {
					$partitions = +$partitioning["partitions"];
					for ($i=0; $i < $partitions; $i++) {
						$queries[] = "CREATE TABLE " . idf_escape($name . "_$i") . " PARTITION OF " . idf_escape($name) . " FOR VALUES WITH (MODULUS $partitions, REMAINDER $i)";
					}
				} else {
					$prev = "MINVALUE";
					foreach ($partitioning["partition_names"] as $i => $val) {
						$value = $partitioning["partition_values"][$i];
						$partition = " VALUES " . ($partitioning["partition_by"] == 'LIST' ? "IN ($value)" : "FROM ($prev) TO ($value)");
						if ($cockroach) {
							$status .= ($i ? "," : " (") . "\n  PARTITION " . (preg_match('~^DEFAULT$~i', $val) ? $val : idf_escape($val)) . "$partition";
						} else {
							$queries[] = "CREATE TABLE " . idf_escape($name . "_$val") . " PARTITION OF " . idf_escape($name) . " FOR$partition";
						}
						$prev = $value;
					}
					$status .= ($cockroach ? "\n)" : "");
				}
			}
			array_unshift($queries, "CREATE TABLE " . table($name) . " (\n" . implode(",\n", $alter) . "\n)$status");
		} else {
			if ($alter) {
				array_unshift($queries, "ALTER TABLE " . table($table) . "\n" . implode(",\n", $alter));
			}
			if ($foreign) {
				$queries[] = "ALTER TABLE " . table($name) . "\n" . implode(",\n", $foreign); // after renaming the columns and the table
			}
		}
		if ($sequence) {
			array_unshift($queries, $sequence);
		}
		if ($comment !== null) {
			$queries[] = "COMMENT ON TABLE " . table($name) . " IS " . q($comment);
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		if ($auto_increment != "") {
			// the auto increment column is found after the alter because it could be added or renamed by it
			foreach (fields($name) as $field_name => $field) {
				if ($field["auto_increment"]) {
					return !!queries("SELECT setval(pg_get_serial_sequence(" . q(table($name)) . ", " . q($field_name) . "), $auto_increment)");
				}
			}
		}
		return true;
	}

	function alter_indexes(string $table, $alter) {
		$create = array();
		$drop = array();
		$queries = array();
		$concurrently = (support("concurrent_indexes") && $_POST["concurrently"] ? " CONCURRENTLY" : "");
		foreach ($alter as $val) {
			if (
				$val[0] == "UNIQUE" && $val[2] == "DROP"
				&& !get_val("SELECT 1 FROM pg_constraint JOIN pg_class ON conindid = pg_class.oid WHERE conrelid = " . driver()->tableOid($table) . " AND relname = " . q($val[1]))
			) {
				$val[0] = "INDEX"; // CREATE UNIQUE INDEX without a constraint, e.g. an invalid one
			}
			if ($val[0] != "INDEX") {
				//! descending UNIQUE indexes result in syntax error
				$create[] = ($val[2] == "DROP"
					? "\nDROP CONSTRAINT " . idf_escape($val[1])
					: "\nADD" . ($val[1] != "" ? " CONSTRAINT " . idf_escape($val[1]) : "") . " $val[0] " . ($val[0] == "PRIMARY" ? "KEY " : "") . "(" . implode(", ", $val[2]) . ")"
				);
			} elseif ($val[2] == "DROP") {
				$drop[] = idf_escape($val[1]);
			} else {
				$queries[] = "CREATE INDEX$concurrently " . idf_escape($val[1] != "" ? $val[1] : uniqid($table . "_"))
					. " ON " . table($table)
					. ($val[3] ? " USING $val[3]" : "")
					. " (" . implode(", ", $val[2]) . ")"
					. ($val[4] ? " WHERE $val[4]" : "")
				;
			}
		}
		if ($create) {
			array_unshift($queries, "ALTER TABLE " . table($table) . implode(",", $create));
		}
		if ($drop) {
			// DROP INDEX CONCURRENTLY accepts only one index
			$queries = array_merge(($concurrently
				? array_map(function ($idf) {
					return "DROP INDEX CONCURRENTLY $idf";
				}, $drop)
				: array("DROP INDEX " . implode(", ", $drop))
			), $queries);
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		return true;
	}

	function truncate_tables(array $tables): bool {
		return !!queries("TRUNCATE " . implode(", ", array_map('Adminer\table', $tables)));
	}

	/** Group tables and views by the command dropping them
	* @param TableStatus[] $tables
	* @return array<string, list<string>> [$kind => [$table]] dropping the objects of one kind by a single command succeeds even if they depend on each other
	*/
	function drop_kinds(array $tables): array {
		$return = array("MATERIALIZED VIEW" => array(), "VIEW" => array(), "TABLE" => array()); // views are dropped first, they can depend on the tables
		foreach ($tables as $name => $table_status) {
			//! foreign tables have Engine 'table' but they need DROP FOREIGN TABLE
			$return[strtoupper($table_status["Engine"])][] = table($name);
		}
		return array_filter($return);
	}

	function drop_views(array $views) {
		return drop_tables($views);
	}

	function drop_tables(array $tables) {
		$statuses = array();
		foreach ($tables as $table) {
			$statuses[$table] = table_status1($table);
		}
		foreach (drop_kinds($statuses) as $kind => $names) {
			if (!queries("DROP $kind " . implode(", ", $names))) {
				return false;
			}
		}
		return true;
	}

	function move_tables(array $tables, array $views, string $target): bool {
		foreach (array_merge($tables, $views) as $table) {
			$status = table_status1($table);
			if (!queries("ALTER " . strtoupper($status["Engine"]) . " " . table($table) . " SET SCHEMA " . idf_escape($target))) {
				return false;
			}
		}
		return true;
	}

	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array("Statement" => "EXECUTE PROCEDURE ()");
		}
		$columns = array();
		$where = "WHERE trigger_schema = current_schema() AND event_object_table = " . q($table) . " AND trigger_name = " . q($name);
		foreach (get_rows("SELECT * FROM information_schema.triggered_update_columns $where") as $row) {
			$columns[] = $row["event_object_column"];
		}
		$return = array();
		foreach (
			get_rows('SELECT trigger_name AS "Trigger", action_timing AS "Timing", event_manipulation AS "Event", \'FOR EACH \' || action_orientation AS "Type", action_statement AS "Statement"
FROM information_schema.triggers' . "
$where
ORDER BY event_manipulation DESC") as $row
		) {
			if ($columns && $row["Event"] == "UPDATE") {
				$row["Event"] .= " OF";
			}
			$row["Of"] = implode(", ", $columns);
			if ($return) {
				$row["Event"] .= " OR $return[Event]";
			}
			$return = $row;
		}
		return $return;
	}

	function triggers(string $table): array {
		$return = array();
		$functions = array();
		foreach (
			get_rows('SELECT t.tgname, r.routine_schema AS ns, r.specific_name AS function, r.routine_name AS name
FROM pg_catalog.pg_trigger t
JOIN information_schema.routines r ON substring(r.specific_name, \'[0-9]+$\')::oid = t.tgfoid
WHERE NOT t.tgisinternal AND t.tgrelid = (
	SELECT c.oid FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relname = ' . q($table) . '
)') as $row
		) { // information_schema.routines lists only the functions accessible to the user
			$functions[array_shift($row)] = $row;
		}
		foreach (get_rows("SELECT * FROM information_schema.triggers WHERE trigger_schema = current_schema() AND event_object_table = " . q($table)) as $row) {
			$trigger = trigger($row["trigger_name"], $table);
			$return[$trigger["Trigger"]] = array($trigger["Timing"], $trigger["Event"]);
			if ($functions[$trigger["Trigger"]]) {
				$return[$trigger["Trigger"]][] = $functions[$trigger["Trigger"]];
			}
		}
		return $return;
	}

	function trigger_options(): array {
		return array(
			"Timing" => array("BEFORE", "AFTER"),
			"Event" => array(
				"INSERT", "UPDATE", "UPDATE OF", "DELETE",
				"INSERT OR UPDATE", "INSERT OR UPDATE OF", "DELETE OR INSERT", "DELETE OR UPDATE", "DELETE OR UPDATE OF",
				"DELETE OR INSERT OR UPDATE", "DELETE OR INSERT OR UPDATE OF",
			),
			"Type" => array("FOR EACH ROW", "FOR EACH STATEMENT"),
		);
	}

	function routine(string $name, string $type): array {
		$options = routine_options($type);
		// the characteristics are not in information_schema, let the server compose the SQL clauses so that we don't depend on the boolean representation
		$selects = array_intersect_key(array(
			"VOLATILITY" => "CASE p.provolatile WHEN 'i' THEN 'IMMUTABLE' WHEN 's' THEN 'STABLE' ELSE 'VOLATILE' END",
			"NULL_INPUT" => "CASE WHEN p.proisstrict THEN 'RETURNS NULL ON NULL INPUT' ELSE 'CALLED ON NULL INPUT' END",
			"SECURITY" => "CASE WHEN p.prosecdef THEN 'SECURITY DEFINER' ELSE 'SECURITY INVOKER' END",
			"PARALLEL" => "CASE p.proparallel WHEN 's' THEN 'PARALLEL SAFE' WHEN 'r' THEN 'PARALLEL RESTRICTED' ELSE 'PARALLEL UNSAFE' END",
		), $options);
		foreach ($selects as $key => $select) {
			$selects[$key] = "$select AS \"$key\"";
		}
		$rows = get_rows('SELECT r.routine_definition AS definition, LOWER(r.external_language) AS language, ' . ($selects ? implode(', ', $selects) . ', ' : '') . 'r.*
FROM information_schema.routines r
LEFT JOIN pg_catalog.pg_proc p ON p.oid::text = substring(r.specific_name, \'[0-9]+$\')
WHERE r.routine_schema = current_schema() AND r.specific_name = ' . q($name)); // LEFT JOIN - the characteristics fall back to the defaults if the OID cannot be found
		if (!$rows) {
			return array();
		}
		$return = $rows[0];
		$return["definition"] = trim("$return[definition]", "\r\n"); // create_routine() puts the body between newlines
		$return["options"] = array_intersect_key($return, $options);
		$return["returns"] = array("type" => preg_replace('~^_(.*)~', '\1[]', "$return[type_udt_name]")); // _int4 - array of int4
		$return["fields"] = get_rows("SELECT COALESCE(parameter_name, ordinal_position::text) AS field,
	CASE data_type WHEN 'USER-DEFINED' THEN udt_name WHEN 'ARRAY' THEN substr(udt_name, 2) || '[]' ELSE data_type END AS type,
	character_maximum_length AS length, parameter_mode AS inout, parameter_default AS \"default\", TRUE AS \"null\"
FROM information_schema.parameters
WHERE specific_schema = current_schema() AND specific_name = " . q($name) . "
ORDER BY ordinal_position");
		return $return;
	}

	function routines(): array {
		return get_rows('SELECT specific_name AS "SPECIFIC_NAME", routine_type AS "ROUTINE_TYPE", routine_name AS "ROUTINE_NAME", type_udt_name AS "DTD_IDENTIFIER"
FROM information_schema.routines
WHERE routine_schema = current_schema()' . (connection()->flavor == 'cockroach' ? '' : "
AND substring(specific_name, '[0-9]+\$')::oid NOT IN (SELECT objid FROM pg_catalog.pg_depend WHERE classid = 'pg_proc'::regclass AND deptype = 'e')") . '
ORDER BY SPECIFIC_NAME'); // 'e' - functions created by extensions
	}

	function routine_languages(): array {
		$return = array();
		foreach (get_vals("SELECT LOWER(lanname) FROM pg_catalog.pg_language") as $language) {
			$return[$language] = (preg_match('~sql$~', $language) ? "pgsql" : "txt"); // we don't ship the highlighters of the other languages, e.g. plperl or c
		}
		return $return;
	}

	function routine_options(string $routine): array {
		// CockroachDB doesn't support PARALLEL and stores SECURITY DEFINER without reporting it in pg_proc.prosecdef, offering it would silently reset it
		$cockroach = (connection()->flavor == 'cockroach');
		$security = ($cockroach ? array() : array("SECURITY" => array("SECURITY INVOKER", "SECURITY DEFINER")));
		if ($routine == "PROCEDURE") {
			return $security; // a procedure accepts no other characteristic
		}
		return array(
			"VOLATILITY" => array("VOLATILE", "STABLE", "IMMUTABLE"),
			"NULL_INPUT" => array("CALLED ON NULL INPUT", "RETURNS NULL ON NULL INPUT"),
		) + $security + ($cockroach ? array() : array(
			"PARALLEL" => array("PARALLEL UNSAFE", "PARALLEL RESTRICTED", "PARALLEL SAFE"),
		));
	}

	function routine_id(string $name, array $row): string {
		$return = array();
		foreach ($row["fields"] as $field) {
			$length = $field["length"];
			$return[] = $field["type"] . ($length ? "($length)" : "");
		}
		return idf_escape($name) . "(" . implode(", ", $return) . ")";
	}

	function last_id($result): string {
		$row = (is_object($result) ? $result->fetch_row() : array());
		return ($row ? $row[0] : 0);
	}

	function explain(Db $connection, string $query) {
		return $connection->query("EXPLAIN $query");
	}

	function found_rows(array $table_status, array $where) {
		if (preg_match("~ rows=([0-9]+)~", get_val("EXPLAIN SELECT * FROM " . idf_escape($table_status["Name"]) . ($where ? " WHERE " . implode(" AND ", $where) : "")), $regs)) {
			return $regs[1];
		}
	}

	function types(bool $extensions = false): array {
		$cockroach = connection()->flavor == 'cockroach';
		// 'b' - base, 'c' - composite, 'd' - domain, 'e' - enum, 'r' - range; 'p' pseudo-types and 'm' multiranges are not created on their own
		$kinds = ($cockroach ? "'e'" : "'b','c','d','e'" . (min_version(9.2) ? ",'r'" : ""));
		return get_key_vals(
			"SELECT t.oid, t.typname
FROM pg_type t
WHERE t.typnamespace = " . driver()->nsOid . "
AND t.typtype IN ($kinds)" . ($cockroach ? "
AND t.typelem = 0" : "
AND (t.typrelid = 0 OR (SELECT c.relkind FROM pg_class c WHERE c.oid = t.typrelid) = 'c')" // pg_type contains also the row type of every table, view and sequence
				. "
AND NOT EXISTS (SELECT 1 FROM pg_type e WHERE e.typarray = t.oid)" // types created automatically for arrays
				. ($extensions ? '' : "
AND t.oid NOT IN (SELECT objid FROM pg_catalog.pg_depend WHERE classid = 'pg_type'::regclass AND deptype = 'e')")) // 'e' - types created by extensions
			. "
ORDER BY t.typname"
		);
	}

	function type_values(int $id): string {
		// to get values from type string: unnest(enum_range(NULL::"$type"))
		$enums = get_vals("SELECT enumlabel FROM pg_enum WHERE enumtypid = $id ORDER BY enumsortorder");
		return ($enums ? "'" . implode("', '", array_map('addslashes', $enums)) . "'" : "");
	}

	/** Get SQL expression returning the name of a collation if it's not the one defined by the type
	* @param string $oid SQL expression with the collation OID
	*/
	function collation_name(string $oid): string {
		return (min_version(9.1) ? "(SELECT collname FROM pg_collation WHERE oid = $oid AND collname != 'default')" : "NULL");
	}

	function type_definition(int $id): array {
		$type = first(get_rows("SELECT typtype, typisdefined::int AS defined, typrelid FROM pg_type WHERE oid = $id"));
		$return = array("kind" => ($type ? $type["typtype"] : ""), "definition" => "");
		if (!$type || !$type["defined"]) { // shell type created by CREATE TYPE without options
			return $return;
		}
		switch ($return["kind"]) {
			case 'e':
				$values = get_vals("SELECT enumlabel FROM pg_enum WHERE enumtypid = $id ORDER BY enumsortorder");
				$return["definition"] = "AS ENUM (" . implode(", ", array_map('Adminer\q', $values)) . ")";
				break;

			case 'c':
				$columns = array();
				foreach (
					get_rows("SELECT attname, format_type(atttypid, atttypmod) AS full_type, " . collation_name("attcollation") . " AS collation
FROM pg_attribute
WHERE attrelid = $type[typrelid] AND attnum > 0 AND NOT attisdropped
ORDER BY attnum") as $row
				) {
					$columns[] = idf_escape($row["attname"]) . " $row[full_type]" . ($row["collation"] ? " COLLATE " . idf_escape($row["collation"]) : "");
				}
				$return["definition"] = "AS (\n\t" . implode(",\n\t", $columns) . "\n)";
				break;

			case 'd':
				$domain = first(get_rows("SELECT format_type(typbasetype, typtypmod) AS base, typnotnull::int AS notnull, typdefault, " . collation_name("typcollation") . " AS collation
FROM pg_type WHERE oid = $id"));
				$return["definition"] = "AS $domain[base]"
					. ($domain["collation"] ? " COLLATE " . idf_escape($domain["collation"]) : "")
					. ($domain["typdefault"] != "" ? " DEFAULT $domain[typdefault]" : "") // typdefault is an SQL expression
					. ($domain["notnull"] ? " NOT NULL" : "")
				;
				// 'n' - NOT NULL constraint created since PostgreSQL 17, it's already covered by typnotnull
				foreach (get_rows("SELECT conname, pg_get_constraintdef(oid) AS definition FROM pg_constraint WHERE contypid = $id AND contype != 'n' ORDER BY conname") as $row) {
					$return["definition"] .= " CONSTRAINT " . idf_escape($row["conname"]) . " $row[definition]"; // definition is CHECK (...)
				}
				break;

			case 'r':
				$range = first(get_rows("SELECT format_type(rngsubtype, NULL) AS subtype,
(SELECT opcname FROM pg_opclass WHERE oid = rngsubopc) AS subtype_opclass,
" . collation_name("rngcollation") . " AS collation,
NULLIF(rngcanonical, 0)::regproc::text AS canonical,
NULLIF(rngsubdiff, 0)::regproc::text AS subtype_diff" . (min_version(14) ? ",
(SELECT typname FROM pg_type WHERE oid = rngmultitypid) AS multirange_type_name" : "") . "
FROM pg_range WHERE rngtypid = $id"));
				$options = array();
				foreach (array("subtype" => 0, "subtype_opclass" => 1, "collation" => 1, "canonical" => 0, "subtype_diff" => 0, "multirange_type_name" => 1) as $key => $escape) {
					if ($range[$key] != "") {
						$options[] = strtoupper($key) . " = " . ($escape ? idf_escape($range[$key]) : $range[$key]);
					}
				}
				$return["definition"] = "AS RANGE (" . implode(", ", $options) . ")";
		}
		//! 'b' - base types, they are created only by a superuser so they are usually a part of an extension
		return $return;
	}

	function schemas(): array {
		return get_vals("SELECT nspname FROM pg_namespace ORDER BY nspname");
	}

	function get_schema(): string {
		if ($_GET["ns"] != "") {
			return $_GET["ns"]; // set_schema() keeps it
		}
		return (string) get_val("SELECT current_schema()"); // NULL if no schema in search_path exists or is visible
	}

	function set_schema(string $schema, ?Db $connection2 = null): bool {
		$_GET["ns"] = $schema;
		// SET search_path accepts a schema which doesn't exist
		$return = get_val("SELECT set_config('search_path', " . q(idf_escape($schema)) . ", false) FROM pg_namespace WHERE nspname = " . q($schema), 0, $connection2);
		driver()->setUserTypes(types(true)); //! get types from current_schemas('t')
		return !!$return;
	}

	function schema_comment(string $schema): string {
		return (string) get_val("SELECT obj_description(oid, 'pg_namespace') FROM pg_namespace WHERE nspname = " . q($schema));
	}

	function set_schema_comment(string $schema, string $comment): bool {
		return !!queries("COMMENT ON SCHEMA " . idf_escape($schema) . " IS " . q($comment)); // an empty comment removes it
	}

	/** Get SQL commands dropping all exported tables and views
	* @param TableStatus[] $tables
	*/
	function drop_sql(array $tables): string {
		$return = "";
		foreach (drop_kinds($tables) as $kind => $names) {
			$return .= "DROP $kind IF EXISTS " . implode(", ", $names) . ";\n";
		}
		return ($return ? "$return\n" : "");
	}

	// create_sql() produces CREATE TABLE without FK CONSTRAINTs
	// foreign_keys_sql() produces all FK CONSTRAINTs as ALTER TABLE ... ADD CONSTRAINT
	// so that all FKs can be added after all tables have been created, avoiding any need to reorder CREATE TABLE statements in order of their FK dependencies
	function foreign_keys_sql(string $table): string {
		$return = "";

		$fkeys = foreign_keys($table);
		ksort($fkeys);
		// a partition gets the keys of its parent and a key referencing a partitioned table has a clone for each partition
		$cloned = (min_version(11) ? array_flip(get_vals("SELECT conname FROM pg_constraint WHERE conrelid = " . driver()->tableOid($table) . " AND contype = 'f' AND conparentid != 0")) : array());
		$only = (driver()->partitionsInfo($table) ? "" : "ONLY "); // a partitioned table rejects ONLY

		foreach (array_diff_key($fkeys, $cloned) as $fkey_name => $fkey) {
			// the definition names the target table in another schema with the schema
			$return .= "ALTER TABLE $only" . table($table) . " ADD CONSTRAINT " . idf_escape($fkey_name) . " "
				. preg_replace_callback('~( REFERENCES )([^(.]+)\(~', function (array $match): string {
					return $match[1] . table(idf_unescape($match[2])) . "(";
				}, $fkey["definition"]) . ";\n";
		}

		return ($return ? "$return\n" : $return);
	}

	/** Get commands creating indexes of a table or a materialized view
	* @param string $primary index which is already a part of CREATE TABLE
	* @return string starts with an empty line before each command
	*/
	function indexes_sql(string $table, string $primary = ""): string {
		$return = "";
		// pg_get_indexdef() always qualifies the table by the schema, quote_ident() quotes the same way
		$query = "SELECT indexdef, quote_ident(schemaname) || '.' || quote_ident(tablename) AS qualified, quote_ident(current_database()) AS db
FROM pg_catalog.pg_indexes
WHERE schemaname = current_schema() AND tablename = " . q($table) . ($primary != "" ? " AND indexname != " . q($primary) : "") . (min_version(11) ? "
AND NOT EXISTS (SELECT 1 FROM pg_inherits WHERE inhrelid = (quote_ident(schemaname) || '.' || quote_ident(indexname))::regclass)" : ""); // a partition gets the indexes of its parent
		foreach (get_rows($query, null, "-- ") as $row) {
			// CockroachDB qualifies also by the database, the leading space matches also ON ONLY in a partitioned table
			$return .= "\n\n" . str_replace(array(" $row[db].$row[qualified] USING ", " $row[qualified] USING "), " " . table($table) . " USING ", $row["indexdef"]) . ";";
		}
		return $return;
	}

	function create_sql(string $table, ?bool $auto_increment, string $style): string {
		$return_parts = array();
		$sequences = array();
		$sequences_owned = array(); // ALTER SEQUENCE commands linking the sequences to their columns
		$sequence_values = array(); // sequences whose value is restored after the table is created

		$status = table_status1($table);
		if (is_view($status)) {
			$view = view($table);
			// Engine is 'view' or 'materialized view', only a materialized view can have indexes
			$create = "CREATE " . strtoupper($status["Engine"]) . " " . table($table) . " AS " . rtrim($view["select"], ";") . ";";
			return rtrim($create . indexes_sql($table), ';');
		}
		$fields = fields($table);

		if (count($status) < 2 || empty($fields)) {
			return "";
		}

		// comments for table & fields
		$comments = ($status['Comment'] ? "\n\nCOMMENT ON TABLE " . table($status['Name']) . " IS " . q($status['Comment']) . ";" : "");
		foreach ($fields as $field_name => $field) {
			if ($field['comment']) {
				$comments .= "\n\nCOMMENT ON COLUMN " . table($status['Name']) . "." . idf_escape($field_name) . " IS " . q($field['comment']) . ";";
			}
		}

		$partition = driver()->partitionsInfo($status['Name']);
		$partition_by = ($partition ? "\nPARTITION BY $partition[partition_by]($partition[partition])" : "");

		if ($status['partition_of'] != "") {
			// the columns, defaults, primary key, inherited checks, indexes and triggers come from the parent
			$table_oid = driver()->tableOid($table);
			$checks = get_vals("SELECT 'CONSTRAINT ' || quote_ident(conname) || ' ' || pg_get_constraintdef(oid)
FROM pg_constraint
WHERE conrelid = $table_oid AND contype = 'c' AND conislocal
ORDER BY conname");
			$return = "CREATE TABLE " . table($status['Name']) . " PARTITION OF " . table($status['partition_of'])
				. ($checks ? " (\n    " . implode(",\n    ", $checks) . "\n)" : "")
				. " " . get_val("SELECT pg_get_expr(relpartbound, oid) FROM pg_class WHERE oid = $table_oid") // FOR VALUES ... or DEFAULT
				. "$partition_by;$comments" . indexes_sql($table)
			;
			return rtrim($return, ';');
		}

		$return = "CREATE TABLE " . table($status['Name']) . " (\n    ";
		$table_literal = q(table($status['Name'])); // the table name as expected by pg_get_serial_sequence()

		// fields' definitions
		foreach ($fields as $field) {
			$serial_sequence = "";
			if ($field['default'] == "nextval('$status[Name]_$field[field]_seq')") {
				$serial_sequence = table("$status[Name]_$field[field]_seq"); // the serial type re-creates it under the same name
				$field['default'] = null;
				$field['full_type'] = preg_replace('~int(eger)?~', 'serial', $field['full_type']);
			}

			$part = idf_escape($field['field']) . ' ' . full_type_sql($field)
				. preg_replace_callback('~(nextval\(\')([^.\']+)\'~', function (array $match): string {
					return $match[1] . str_replace("'", "''", table(idf_unescape($match[2]))) . "'"; // a sequence in another schema contains the dot
				}, default_value($field))
				. ($field['null'] ? "" : " NOT NULL");
			$return_parts[] = $part;

			// sequences for fields
			if (preg_match('~nextval\(\'([^\']+)\'\)~', $field['default'], $matches)) {
				$sequence_name = $matches[1];
				$sq = first(get_rows((min_version(10)
					? "SELECT *, cache_size AS cache_value FROM pg_sequences WHERE schemaname = current_schema() AND sequencename = " . q(idf_unescape($sequence_name))
					: "SELECT * FROM $sequence_name"
				), null, "-- "));
				$sequence = table(idf_unescape($sequence_name));
				$sequences[] = ($style == "DROP+CREATE" ? "DROP SEQUENCE IF EXISTS $sequence;\n" : "")
					. "CREATE SEQUENCE $sequence INCREMENT $sq[increment_by] MINVALUE $sq[min_value] MAXVALUE $sq[max_value]"
					. " CACHE $sq[cache_value];"
				;
				if (get_val("SELECT pg_get_serial_sequence($table_literal, " . q($field['field']) . ")")) {
					// the sequence is owned by the column but CREATE SEQUENCE can't say it before the table is created
					$sequences_owned[] = "\n\nALTER SEQUENCE $sequence OWNED BY " . table($status['Name']) . "." . idf_escape($field['field']) . ";";
				}
				if ($auto_increment) {
					$sequence_values[] = $sequence;
				}
			} elseif ($auto_increment && $field['auto_increment']) {
				// the sequence of a serial or identity column is created by CREATE TABLE
				// a column can own more sequences than the one in its default so pg_get_serial_sequence() is used only without a default
				// pg_get_serial_sequence() always qualifies the name, regclass qualifies it only outside search_path which is the exported schema
				$sequence = ($serial_sequence ? "" : get_val("SELECT pg_get_serial_sequence($table_literal, " . q($field['field']) . ")::regclass"));
				$sequence_values[] = ($sequence ? table(idf_unescape($sequence)) : $serial_sequence);
			}
		}

		// adding sequences before table definition
		if (!empty($sequences)) {
			$return = implode("\n\n", $sequences) . "\n\n$return";
		}

		$primary = "";
		foreach (indexes($table) as $index_name => $index) {
			if ($index['type'] == 'PRIMARY') {
				$primary = $index_name;
				$return_parts[] = "CONSTRAINT " . idf_escape($index_name) . " PRIMARY KEY (" . implode(', ', array_map('Adminer\idf_escape', $index['columns'])) . ")";
			}
		}

		foreach (driver()->checkConstraints($table) as $conname => $consrc) {
			$return_parts[] = "CONSTRAINT " . idf_escape($conname) . " CHECK ($consrc)";
		}
		$return .= implode(",\n    ", $return_parts) . "\n)";

		$return .= $partition_by;
		$return .= (min_version(12) ? "" : "\nWITH (oids = " . ($status['Oid'] ? 'true' : 'false') . ")") . ";";
		$return .= implode($sequences_owned);
		$return .= $comments;
		$return .= indexes_sql($table, $primary);

		foreach (array_filter($sequence_values) as $sequence) {
			$sq = first(get_rows("SELECT last_value, is_called::int FROM $sequence", null, "-- "));
			if ($sq['is_called']) { // an unused sequence has nothing to restore
				// setval() in a DO block - a plain SELECT would print a result in the import, ALTER SEQUENCE RESTART would leave is_called false
				$return .= "\n\nDO \$\$ BEGIN PERFORM setval(" . q($sequence) . ", $sq[last_value]); END \$\$;";
			}
		}

		return rtrim($return, ';');
	}

	function truncate_sql(string $table): string {
		return "TRUNCATE " . table($table);
	}

	/** Get SQL command truncating all tables whose data is exported
	* @param list<string> $tables
	* @return string truncating the tables by a single command succeeds even if they reference each other, one by one it fails
	*/
	function truncate_all_sql(array $tables): string {
		return ($tables ? "TRUNCATE " . implode(", ", array_map('Adminer\table', $tables)) . ";\n\n" : "");
	}

	function trigger_sql(string $table): string {
		$status = table_status1($table);
		$return = "";
		// a partition gets the triggers of its parent, PostgreSQL < 13 marks them internal so that triggers() doesn't list them
		$cloned = (min_version(13) ? array_flip(get_vals("SELECT tgname FROM pg_trigger WHERE tgrelid = " . driver()->tableOid($table) . " AND tgparentid != 0")) : array());
		foreach (array_diff_key(triggers($table), $cloned) as $trg_id => $trg) {
			$trigger = trigger($trg_id, $status['Name']);
			$return .= "\nCREATE TRIGGER " . idf_escape($trigger['Trigger']) . " $trigger[Timing] $trigger[Event] ON "
				. table($status['Name']) . " $trigger[Type] $trigger[Statement];;\n";
		}
		return $return;
	}


	function use_sql(string $database, string $style = ""): string {
		$name = idf_escape($database);
		$return = "";
		if (preg_match('~CREATE~', $style)) {
			if ($style == "DROP+CREATE") {
				$return = "DROP DATABASE IF EXISTS $name;\n";
			}
			$return .= "CREATE DATABASE $name;\n"; //! get info from pg_database
		}
		return "$return\\connect $name";
	}

	/** Get SQL commands creating and selecting the exported schema
	* @param 'USE'|'DROP+CREATE'|'CREATE' $style
	*/
	function use_schema_sql(string $schema, string $style): string {
		$name = idf_escape($schema);
		$return = "";
		if (preg_match('~CREATE~', $style)) {
			if ($style == "DROP+CREATE") {
				$return = "DROP SCHEMA IF EXISTS $name CASCADE;\n";
			}
			$return .= "CREATE SCHEMA IF NOT EXISTS $name;\n"; // a new database contains the public schema
			$comment = schema_comment($schema);
			if ($comment != "") {
				$return .= "COMMENT ON SCHEMA $name IS " . q($comment) . ";\n";
			}
		}
		return $return . "SET search_path TO $name";
	}

	function show_variables(): array {
		return get_rows("SHOW ALL");
	}

	function process_list(): array {
		return get_rows("SELECT * FROM pg_stat_activity ORDER BY " . (min_version(9.2) ? "pid" : "procpid"));
	}

	function convert_field(array $field) {
		// a PostGIS geometry displays as hex encoded WKB; EWKT keeps the SRID unlike ST_AsText() and is accepted back by the geometry input, so unconvert_field() is not needed
		// the type is matched only unqualified - a qualified type means the extension is outside search_path where ST_AsEWKT() would not resolve either
		if (preg_match('~^(geometry|geography)$~', $field["type"]) && strpos($field["full_type"], "[") === false) {
			return "ST_AsEWKT(" . idf_escape($field["field"]) . ")";
		}
	}

	function unconvert_field(array $field, string $return): string {
		// a literal compared with a composite value would be an anonymous record: input of anonymous composite types is not implemented
		return ($field["composite"] ? "$return::" . full_type_sql($field) : $return);
	}

	function support(string $feature): bool {
		return preg_match('~^(check|columns|comment|database|drop_col|dump|descidx|fast_status|indexes|kill|partial_indexes|routine'
			. '|routine_default|scheme|sequence|sql|table|trigger|type|variables|view'
			. (min_version(9.3) ? '|materializedview' : '')
			. (min_version(11) ? '|procedure' : '')
			. (connection()->flavor == 'cockroach' ? '' : '|deferrable') // https://github.com/cockroachdb/cockroach/issues/31632
			. (connection()->flavor == 'cockroach' ? '' : '|transaction_ddl') // autocommit_before_ddl commits DDL in a transaction
			. (connection()->flavor == 'cockroach' || !min_version(9.1) ? '' : '|extension') // CockroachDB has no real rows in pg_extension
			. (connection()->flavor == 'cockroach' || !min_version(9.2) ? '' : '|concurrent_indexes') // CockroachDB ignores CONCURRENTLY, it always builds indexes online
			. (connection()->flavor == 'cockroach' ? '' : '|processlist') // https://github.com/cockroachdb/cockroach/issues/24745
			. ')$~', $feature)
		;
	}

	function kill_process(string $id) {
		return queries("SELECT pg_terminate_backend(" . number($id) . ")");
	}

	function max_connections(): string {
		return get_val("SHOW max_connections");
	}
}

?>
<?php
add_driver("sqlite", "SQLite");

if (isset($_GET["sqlite"])) {
	define('Adminer\DRIVER', "sqlite");

	if (class_exists("SQLite3") && $_GET["ext"] != "pdo") {
		abstract class SqliteDb extends SqlDb {
			public $extension = "SQLite3";
			private $link;

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$this->link = new \SQLite3($server["path"]);
				if (method_exists($this->link, 'setAuthorizer')) { // PHP 8.0+
					$this->link->setAuthorizer(array($this, 'authorize'));
				}
				$version = \SQLite3::version();
				$this->server_info = $version["versionString"];
				return '';
			}

			function query(string $query, bool $unbuffered = false) {
				$result = adminer()->executeQuery($query, function () use ($query) {
					return @$this->link->query($query);
				});
				$this->error = "";
				if (!$result) {
					$this->errno = $this->link->lastErrorCode();
					$this->error = $this->link->lastErrorMsg();
					return false;
				} elseif ($result->numColumns()) {
					return new Result($result);
				}
				$this->affected_rows = $this->link->changes();
				return true;
			}

			function quote(string $string): string {
				return (is_utf8($string)
					? "'" . $this->link->escapeString($string) . "'"
					: "x'" . bin2hex($string) . "'"
				);
			}
		}

		class Result {
			public $num_rows;
			private $result, $offset = 0;

			function __construct($result) {
				$this->result = $result;
			}

			function fetch_assoc() {
				return $this->result->fetchArray(SQLITE3_ASSOC);
			}

			function fetch_row() {
				return $this->result->fetchArray(SQLITE3_NUM);
			}

			function fetch_field(): \stdClass {
				$types = array(1 => "integer", "real", "text", "blob", "null"); // SQLITE3_INTEGER, SQLITE3_FLOAT, SQLITE3_TEXT, SQLITE3_BLOB, SQLITE3_NULL
				$column = $this->offset++;
				return (object) array(
					"name" => $this->result->columnName($column),
					"native_type" => $types[$this->result->columnType($column)],
				);
			}
		}

	} elseif (extension_loaded("pdo_sqlite")) {
		abstract class SqliteDb extends PdoDb {
			public $extension = "PDO_SQLite";

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$return = $this->dsn(DRIVER . ":" . $server["path"], "", "", array(), (class_exists('Pdo\Sqlite') ? 'Pdo\Sqlite' : 'PDO'));
				if (!$return && method_exists($this->pdo, 'setAuthorizer')) { // PHP 8.5+
					$this->pdo->setAuthorizer(array($this, 'authorize'));
				}
				return $return;
			}

			function quote(string $string): string {
				return (is_utf8($string)
					? parent::quote($string)
					: "x'" . bin2hex($string) . "'" // PDO::quote() mangles binary data
				);
			}

			function store_result($result = null) {
				$affected_rows = $this->affected_rows;
				$return = parent::store_result($result);
				if (!$result && $return === true) {
					$this->affected_rows = $affected_rows; // counted by query(), PDO_SQLite runs only one statement
				}
				return $return;
			}
		}

	}

	if (class_exists('Adminer\SqliteDb')) {
		class Db extends SqliteDb {
			private $attaching = false;
			private $total_changes = 0; // total_changes() after the last statement reporting affected rows

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				parent::attach($server, $username, $password);
				$this->total_changes = 0; // counted per connection
				$this->query("PRAGMA foreign_keys = 1");
				$this->query("PRAGMA busy_timeout = 500");
				return '';
			}

			function query(string $query, bool $unbuffered = false) {
				$return = parent::query($query, $unbuffered);
				if ($this->affected_rows) {
					// SQLite reports the count of the last INSERT, UPDATE or DELETE also after other statements, e.g. DROP TABLE
					$result = parent::query("SELECT total_changes()");
					$row = ($result ? $result->fetch_row() : false);
					if ($row) {
						if ($row[0] == $this->total_changes) {
							$this->affected_rows = 0;
						}
						$this->total_changes = $row[0];
					}
				}
				return $return;
			}

			function select_db(string $filename): bool {
				if (preg_match('~^file:~', $filename) && !check_sqlite_name($filename)) {
					return false;
				}
				$query = "ATTACH " . $this->quote(preg_match("~(^[/\\\\]|:)~", $filename) ? $filename : dirname($_SERVER["SCRIPT_FILENAME"]) . "/$filename") . " AS a";
				$this->attaching = true;
				$attached = is_readable(file_from_uri($filename)) && $this->query($query);
				$this->attaching = false;
				if ($attached) {
					return !self::attach(server_parts(array("path" => $filename)), '', '');
				}
				return false;
			}

			/** Deny attaching a file, also used by VACUUM INTO */
			function authorize(int $action, ?string $arg1): int {
				// 24 - SQLITE_ATTACH, '' is a temporary database used also by VACUUM
				return ($action != 24 || $arg1 === '' || $this->attaching ? 0 : 1); // SQLITE_OK, SQLITE_DENY
			}
		}
	}



	class Driver extends SqlDriver {
		static $extensions = array("SQLite3", "PDO_SQLite");
		static $jush = "sqlite";
		static $passwords = false;

		static $serverFile = true; // the server name is not used, the file is selected as the database

		protected $types = array(array("integer" => 0, "real" => 0, "numeric" => 0, "text" => 0, "blob" => 0));

		public $insertFunctions = array(
			"date" => "current_date",
			"time" => "current_timestamp",
		);
		public $editFunctions = array( // the declared types by their affinity
			"^(?!.*(char|clob|text|blob))." => "+/-",
			"char|clob|text" => "||",
		);

		public $fulltextOperator = "MATCH";
		public $functions = array("hex", "length", "lower", "round", "unixepoch", "upper");
		public $grouping = array("avg", "count", "count distinct", "group_concat", "max", "min", "sum");

		function operators(?array $tableStatus): array {
			$return = array("=", "<", ">", "<=", ">=", "!=", "&", "LIKE", "LIKE %%", "IN", "BETWEEN", "IS NULL", "NOT LIKE", "NOT IN", "IS NOT NULL"); // REGEXP can be user defined function
			if (preg_match('~^fts\d+$~i', (string) idx($tableStatus, "Engine"))) { // table_status() puts the module of a virtual table in Engine
				$return[] = "MATCH"; // FTS accepts it on a single column and on the whole table
			}
			$return[] = "SQL";
			return $return;
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			return parent::connect(":memory:", "", ""); // the password is refused by Adminer::login()
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			if (min_version(3.31, 0, $connection)) {
				$this->generated = array("STORED", "VIRTUAL");
			}
			if (min_version(3.37, 0, $connection)) {
				$this->types[0]["any"] = 0;
			}
		}

		function structuredTypes(): array {
			return array_keys($this->types[0]);
		}

		function quoteBinary(string $s): string {
			return "x" . q(bin2hex($s));
		}

		function typeName(\stdClass $field): string {
			// PDO_SQLite reports the declared type of the column in sqlite:decl_type, the expressions only the PHP type of the value
			$return = strtolower(idx((array) $field, 'sqlite:decl_type', parent::typeName($field)));
			return idx(array("string" => "text", "double" => "real"), $return, $return);
		}

		function engines(): array {
			$return = array("table");
			if (min_version("3.8.2")) {
				if (min_version(3.37)) {
					$return[] = "STRICT";
					$return[] = "STRICT, WITHOUT ROWID";
				}
				$return[] = "WITHOUT ROWID";
			}
			return $return;
		}

		/** Check whether the table is a virtual table
		* @param TableStatus $table_status
		*/
		private function isVirtual(array $table_status): bool {
			$engine = $table_status["Engine"]; // table_status() puts the module of a virtual table there
			return $engine != "" && !in_array($engine, array_merge(array("view"), $this->engines()));
		}

		function supportsIndex(array $table_status): bool {
			return !is_view($table_status) && !$this->isVirtual($table_status); // CREATE INDEX is rejected on a virtual table
		}

		function supportsAlterIndex(array $table_status): bool {
			return $this->supportsIndex($table_status);
		}

		function supportsAlterTable(array $tableStatus): bool {
			return !$this->isVirtual($tableStatus); // a virtual table can be only renamed and dropped
		}

		function shadowTables(string $table): array {
			$return = array();
			if (min_version(3.37)) {
				foreach (get_vals("SELECT name FROM pragma_table_list WHERE schema = 'main' AND type = 'shadow' ORDER BY name") as $name) {
					// a shadow table is named after the virtual table using it and a single word, e.g. posts_fts_data
					if (preg_match('(^' . preg_quote($table) . '_[^_]*$)', $name)) {
						$return[] = array("table" => $name, "ns" => "");
					}
				}
			}
			return $return;
		}

		function fulltextSql(string $name, array $index, string $query, bool $boolean): string {
			return idf_escape($name) . " MATCH " . q($query); // the index is named after the FTS table
		}

		function insertUpdate(string $table, array $rows, array $primary) {
			$values = array();
			foreach ($rows as $set) {
				$values[] = "(" . implode(", ", $set) . ")";
			}
			return queries("REPLACE INTO " . table($table) . " (" . implode(", ", array_keys(reset($rows))) . ") VALUES\n" . implode(",\n", $values));
		}

		function tableHelp(string $name, bool $is_view = false) {
			if (preg_match('~^sqlite_(seq|stat.)~', $name, $match)) {
				return "fileformat2.html#$match[1]tab";
			}
			if (preg_match('~^sqlite(_temp)?_(master|schema)$~', $name)) {
				return "schematab.html";
			}
		}

		function checkConstraints(string $table): array {
			//! could be inside a comment
			$create = get_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . q($table), 0, $this->conn);
			preg_match_all('~\s(?:CONSTRAINT\s+("(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^]]*]|\S+)\s+)?CHECK\s*(\(((?>[^()]+)|(?2))*\))~', $create, $matches, PREG_SET_ORDER);
			$return = array();
			foreach ($matches as $match) {
				$clause = trim(substr($match[2], 1, -1));
				$return[$match[1] != "" ? idf_unescape($match[1]) : $clause] = $clause; // unnamed checks are identified by their clause
			}
			return $return;
		}

		function allFields(): array {
			$return = array();
			if (min_version(3.16)) { // table-valued pragma functions, they get all columns in a single query
				$rows = get_rows('SELECT m.name AS tab, p.name AS field, p.type, p."notnull", p.pk AS ' . idf_escape("primary") . "
FROM sqlite_master m, pragma_table_" . (min_version(3.31) ? "x" : "") . "info(m.name) p
WHERE m.type IN ('table', 'view')" . (min_version(3.31) ? "
AND p.hidden != 1" : "") . (min_version(3.37) ? "
AND m.name NOT IN (SELECT name FROM pragma_table_list WHERE type = 'shadow')" : "") . "
ORDER BY (m.name LIKE 'sqlite_%'), m.name, p.cid", $this->conn);
				foreach ($rows as $row) {
					$row["type"] = type_affinity($row["type"]);
					$row["null"] = !$row["notnull"];
					$return[$row["tab"]][] = $row;
				}
			} else {
				$return = parent::allFields();
			}
			return $return;
		}
	}



	function idf_escape(string $idf): string {
		return '"' . str_replace('"', '""', $idf) . '"';
	}

	function table(string $idf): string {
		return idf_escape($idf);
	}

	function get_databases(bool $flush): array {
		return array();
	}

	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return " $query$where" . ($limit ? $separator . "LIMIT $limit" . ($offset ? " OFFSET $offset" : "") : "");
	}

	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return (preg_match('~^INTO~', $query) || get_val("SELECT sqlite_compileoption_used('ENABLE_UPDATE_DELETE_LIMIT')")
			? limit($query, $where, 1, 0, $separator)
			: " $query WHERE rowid = (SELECT rowid FROM " . table($table) . $where . $separator . "LIMIT 1)" //! use primary key in tables with WITHOUT rowid
		);
	}

	function db_collation(string $db, array $collations): string {
		return get_val("PRAGMA encoding"); // there is no database list so $db == DB
	}

	function logged_user(): string {
		return get_current_user(); // should return effective user
	}

	/** Get the module of a virtual table, empty string for a regular table */
	function virtual_module(string $sql): string {
		return (preg_match('~^CREATE\s+VIRTUAL\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:"[^"]*+"|`[^`]*+`|\[[^\]]*+\]|[^\s(]+)\s+USING\s+([a-z0-9_]+)~i', $sql, $match) ? $match[1] : "");
	}

	/** Get the comments of a table and its columns written as -- on the line of the opening parenthesis and after the column definitions
	* @return string[] ["" => table comment, column name => comment]
	*/
	function parse_comments(string $sql): array {
		$return = array();
		if (virtual_module($sql) != "") {
			return $return;
		}
		preg_match_all('~\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^]]*]|--[^\n]*|/\*.*?\*/|[(),\n]|[^-/\'"`[(),\n]+|[-/]~s', $sql, $matches);
		$depth = 0;
		$names = array(); // name of each definition, false before its first token, null for a table constraint
		$last = ""; // the last token on this line: "(" opening the definitions, "," or "" for anything else
		$newline = true;
		foreach ($matches[0] as $token) {
			if (preg_match('~^--~', $token)) {
				if ($depth == 1 && !$newline) { // a comment on its own line describes nothing
					$name = ($last == "(" ? "" : ($last == "," ? idx($names, count($names) - 2) : end($names)));
					if (is_string($name)) {
						$return[$name] = trim(substr($token, 2));
					}
				}
			} elseif ($token == "\n") {
				$newline = true;
			} elseif (trim($token) != "" && !preg_match('~^/\*~', $token)) {
				$newline = false;
				$last = ($depth == 1 && $token == "," ? "," : ($depth == 0 && $token == "(" ? "(" : ""));
				if ($last) {
					$names[] = false;
				} elseif ($depth == 1 && end($names) === false && $token != "(" && $token != ")") {
					$quoted = preg_match('~^[\'"`[]~', $token);
					$word = ($quoted ? idf_unescape($token) : preg_replace('~\s.*~s', '', trim($token)));
					$names[count($names) - 1] = ($quoted || !preg_match('~^(CONSTRAINT|PRIMARY|UNIQUE|CHECK|FOREIGN)$~i', $word) ? $word : null);
				}
				$depth += ($token == "(" ? 1 : ($token == ")" ? -1 : 0));
			}
		}
		return $return;
	}

	function tables_list(): array {
		// the shadow tables of virtual tables are listed only by table_status()
		return get_key_vals("SELECT name, type FROM sqlite_master WHERE type IN ('table', 'view')"
			. (min_version(3.37) ? " AND name NOT IN (SELECT name FROM pragma_table_list WHERE type = 'shadow')" : "") . "
ORDER BY (name LIKE 'sqlite_%'), name");
	}

	function count_tables(array $databases): array {
		return array();
	}

	/** Get sizes of the whole database
	* @return array<string, int> [$key => $bytes] with keys of table_status()
	*/
	function db_status(): array {
		// sizes of single tables are available only through the dbstat virtual table which reads all pages
		$page_size = get_val("PRAGMA page_size");
		$free = get_val("PRAGMA freelist_count") * $page_size;
		return array(
			"Data_length" => get_val("PRAGMA page_count") * $page_size - $free,
			"Index_length" => 0, // pages of tables and indexes are counted together
			"Data_free" => $free,
		);
	}

	function table_status(string $name = "", bool $fast = false): array {
		$return = array();
		$rows = array();
		if (!$fast && $name == "") {
			connection()->query("PRAGMA optimize = 0x10002"); // update sqlite_stat1; the 0x10000 bit (all tables, not only queried ones) works since SQLite 3.46
			$rows = get_key_vals("SELECT tbl, MAX(CAST(stat AS integer)) FROM sqlite_stat1 GROUP BY tbl");
		}
		foreach (
			get_rows(
				"SELECT name AS Name, type AS Engine, sql, 'rowid' AS Oid, '' AS Auto_increment"
				. (min_version(3.37) ? ", name IN (SELECT name FROM pragma_table_list WHERE type = 'shadow') AS dependent" : "")
				. " FROM sqlite_master WHERE type IN ('table', 'view') "
				. ($name != "" ? "AND name = " . q($name) : "ORDER BY (name LIKE 'sqlite_%'), name")
			) as $row
		) {
			if ($row["Engine"] == "table") {
				$sql = preg_replace('~(?:\s|--[^\n]*|/\*.*?\*/)+$~s', '', $row["sql"]); // the definition can end with a comment
				$suffix = preg_replace('~.*\)~s', '', $sql); // table options are after the last parenthesis
				$row["Engine"] = virtual_module($row["sql"]) ?: (implode(", ", array_filter(array(
					(preg_match('~\bSTRICT\b~i', $suffix) ? "STRICT" : 0),
					(preg_match('~\bWITHOUT\s+ROWID\b~i', $suffix) ? "WITHOUT ROWID" : 0),
				))) ?: "table");
				$row["Comment"] = idx(parse_comments($row["sql"]), "", "");
			}
			unset($row["sql"]);
			$row["Rows"] = idx($rows, $row["Name"], 0);
			$return[$row["Name"]] = $row;
		}
		if (!$fast) {
			foreach (get_rows("SELECT * FROM sqlite_sequence" . ($name != "" ? " WHERE name = " . q($name) : ""), null, "") as $row) {
				$return[$row["name"]]["Auto_increment"] = $row["seq"];
			}
		}
		return $return;
	}

	function is_view(array $table_status): bool {
		return $table_status["Engine"] == "view";
	}

	function fk_support(array $table_status): bool {
		return !get_val("SELECT sqlite_compileoption_used('OMIT_FOREIGN_KEY')");
	}

	/** Get the type affinity of a declared column type */
	function type_affinity(string $type): string {
		$type = strtolower($type);
		return (preg_match('~int~i', $type) ? "integer"
			: (preg_match('~char|clob|text~i', $type) ? "text"
			: (preg_match('~blob~i', $type) ? "blob"
			: (preg_match('~real|floa|doub~i', $type) ? "real"
			: (preg_match('~any~i', $type) ? "any"
			: "numeric"
		)))));
	}

	function fields(string $table): array {
		$return = array();
		$sql = get_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . q($table));
		$privileges = array("select" => 1, "where" => 1, "order" => 1);
		if (!preg_match('~^sqlite(_temp)?_(master|schema)$~', $table)) {
			$privileges += array("insert" => 1, "update" => 1);
		}
		$fts = preg_match('~^fts\d+$~i', virtual_module($sql)); // FTS declares the columns without a type but stores strings
		$comments = parse_comments($sql);
		foreach (get_rows("PRAGMA table_" . (min_version(3.31) ? "x" : "") . "info(" . table($table) . ")") as $row) {
			if ($row["hidden"] == 1) { // the columns of a virtual table usable only in a condition; generated columns have 2 and 3
				continue;
			}
			$name = $row["name"];
			$type = strtolower($row["type"]);
			$default = $row["dflt_value"];
			// the declared type, e.g. varchar(100), is kept by the alter form; a column without a type has the numeric affinity
			preg_match('~^(.+?)\s*(?:\((.*)\))?$~s', $type, $parts);
			$quoted = preg_match("~^'(?:[^']|'')*'$~", $default);
			$return[$name] = array(
				"field" => $name,
				"type" => ($fts ? "text" : ($parts ? $parts[1] : type_affinity($type))),
				"full_type" => $type,
				"length" => ($fts ? "" : idx($parts, 2, "")),
				"default" => ($quoted ? idf_unescape($default) : ($default == "NULL" ? null : $default)),
				"default_sql" => ($default !== null && !$quoted && $default != "NULL" && !is_numeric($default)), // the pragma returns expressions without parentheses
				"null" => !$row["notnull"],
				"privileges" => $privileges,
				"primary" => $row["pk"],
				"comment" => idx($comments, $name, ""),
			);
			if ($row["pk"] && preg_match('~\bAUTOINCREMENT\b~i', $sql)) {
				$return[$name]["auto_increment"] = true;
			}
		}
		$idf = '[(,]\s*(("[^"]*+")+|[a-z0-9_]+)'; // column name at the beginning of a column definition
		$rest = '(?:[^,()\']|\'[^\']*+\'|\([^)]*+\))*?'; // rest of the column definition, never crossing to the next column
		preg_match_all('~' . $idf . '\s+text\b' . $rest . 'COLLATE\s+(\'[^\']+\'|[a-z0-9_]+)~i', $sql, $matches, PREG_SET_ORDER);
		foreach ($matches as $match) {
			$name = idf_unescape($match[1]);
			if ($return[$name]) {
				$return[$name]["collation"] = trim($match[3], "'");
			}
		}
		preg_match_all('~' . $idf . '\s' . $rest . 'GENERATED\s+ALWAYS\s+AS\s*\((.+?)\)\s+(STORED|VIRTUAL)~i', $sql, $matches, PREG_SET_ORDER);
		foreach ($matches as $match) {
			$name = idf_unescape($match[1]);
			if ($return[$name]) {
				$return[$name]["default"] = $match[3];
				$return[$name]["generated"] = strtoupper($match[4]);
			}
		}
		return $return;
	}

	function indexes(string $table, ?Db $connection2 = null): array {
		$connection2 = connection($connection2);
		$return = array();
		$sql = get_val("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . q($table), 0, $connection2);
		if (preg_match('~^fts\d+$~i', virtual_module($sql))) {
			// the index is named after the table because the column of this name searches all columns at once
			return array($table => array("type" => "FULLTEXT", "columns" => array_keys(fields($table)), "lengths" => array(), "descs" => array()));
		}
		if (preg_match('~\bPRIMARY\s+KEY\s*\((([^)"]+|"[^"]*"|`[^`]*`)++)~i', $sql, $match)) {
			$return[""] = array("type" => "PRIMARY", "columns" => array(), "lengths" => array(), "descs" => array());
			preg_match_all('~((("[^"]*+")+|(?:`[^`]*+`)+)|(\S+))(\s+(ASC|DESC))?(,\s*|$)~i', $match[1], $matches, PREG_SET_ORDER);
			foreach ($matches as $match) {
				$return[""]["columns"][] = idf_unescape($match[2]) . $match[4];
				$return[""]["descs"][] = (preg_match('~DESC~i', $match[5]) ? '1' : null);
			}
		}
		if (!$return) {
			foreach (get_rows("PRAGMA table_info(" . table($table) . ")", $connection2) as $row) {
				if ($row["pk"]) {
					$return[""] = array("type" => "PRIMARY", "columns" => array($row["name"]), "lengths" => array(), "descs" => array(null));
				}
			}
		}
		$sqls = get_key_vals("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = " . q($table), $connection2);
		foreach (get_rows("PRAGMA index_list(" . table($table) . ")", $connection2) as $row) {
			$name = $row["name"];
			$index = array("type" => ($row["unique"] ? "UNIQUE" : "INDEX"));
			$index["lengths"] = array();
			$index["descs"] = array();
			foreach (get_rows("PRAGMA index_info(" . idf_escape($name) . ")", $connection2) as $row1) {
				$index["columns"][] = $row1["name"];
				$index["descs"][] = null;
			}
			if (preg_match('~^CREATE( UNIQUE)? INDEX ' . preg_quote(idf_escape($name) . ' ON ' . idf_escape($table), '~') . ' \((.*)\)$~i', $sqls[$name], $regs)) {
				preg_match_all('/("[^"]*+")+( DESC)?/', $regs[2], $matches);
				foreach ($matches[2] as $key => $val) {
					if ($val) {
						$index["descs"][$key] = '1';
					}
				}
			}
			if (!$return[""] || $index["type"] != "UNIQUE" || $index["columns"] != $return[""]["columns"] || $index["descs"] != $return[""]["descs"] || !preg_match("~^sqlite_~", $name)) {
				$return[$name] = $index;
			}
		}
		return $return;
	}

	function foreign_keys(string $table): array {
		$return = array();
		foreach (get_rows("PRAGMA foreign_key_list(" . table($table) . ")") as $row) {
			$foreign_key = &$return[$row["id"]];
			if (!$foreign_key) {
				$foreign_key = $row;
			}
			$foreign_key["source"][] = $row["from"];
			$foreign_key["target"][] = $row["to"];
		}
		return $return;
	}

	function view(string $name): array {
		//! identifiers may be inside []
		// (?=\S) - all whitespace with U
		return array("select" => preg_replace('~^(?:[^`"[]+|`[^`]*`|"[^"]*")* AS\s+(?=\S)~iU', '', get_val("SELECT sql FROM sqlite_master WHERE type = 'view' AND name = " . q($name))));
	}

	function collations(): array {
		return (isset($_GET["create"]) ? get_vals("PRAGMA collation_list", 1) : array());
	}

	function information_schema(string $db, string $schema = ""): bool {
		return false;
	}

	function error(): string {
		return h(connection()->error);
	}

	function check_sqlite_name(string $name): bool {
		// avoid creating PHP files on unsecured servers
		$extensions = "db|sdb|sqlite";
		// PDO_SQLite opens file: as URI since PHP 8.1, SQLite decodes % in its path and ends it by ? or #
		$uri = (connection()->extension == "PDO_SQLite" && PHP_VERSION_ID >= 80100 ? "file:[^?#%\\0]+\\.($extensions)(\\?[^\\0]*)?|" : "");
		if (!preg_match("~^($uri(?!file:)[^\\0]*\\.($extensions))\\z~", $name)) {
			connection()->error = lang(43, str_replace("|", ", ", $extensions));
			return false;
		}
		return true;
	}

	/** Get the file path from a file: URI checked by check_sqlite_name() */
	function file_from_uri(string $name): string {
		// SQLite skips the authority and / before a Windows drive letter
		return (preg_match('~^file:(//[^/]*)?(/(?=[a-zA-Z]:))?([^?]*)~', $name, $match) ? $match[3] : $name);
	}

	function create_database(string $db, string $collation) {
		if (file_exists(file_from_uri($db))) {
			connection()->error = lang(44);
			return false;
		}
		if (!check_sqlite_name($db)) {
			return false;
		}
		try {
			$link = new Db();
			$link->attach(server_parts(array("path" => $db)), '', '');
		} catch (\Exception $ex) {
			connection()->error = $ex->getMessage();
			return false;
		}
		$link->query('PRAGMA encoding = "UTF-8"');
		$link->query('CREATE TABLE adminer (i)'); // otherwise creates empty file
		$link->query('DROP TABLE adminer');
		return true;
	}

	function drop_databases(array $databases): bool {
		connection()->attach(server_parts(array("path" => ":memory:")), '', ''); // to unlock file, doesn't work in PDO on Windows
		foreach ($databases as $db) {
			if (!check_sqlite_name($db)) {
				return false;
			}
			if (!@unlink(file_from_uri($db))) {
				connection()->error = lang(44);
				return false;
			}
		}
		return true;
	}

	function rename_database(string $name, string $collation): bool {
		if (!check_sqlite_name($name)) {
			return false;
		}
		connection()->attach(server_parts(array("path" => ":memory:")), '', '');
		connection()->error = lang(44);
		return @rename(file_from_uri(DB), file_from_uri($name));
	}

	function auto_increment(): string {
		return " PRIMARY KEY AUTOINCREMENT";
	}

	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$use_all_fields = ($table == "" || $foreign || $engine || $comment !== null);
		foreach ($fields as $field) {
			if ($field[0] != "" || !$field[1] || $field[2] || $field[1][5]) { // ADD COLUMN can't end with a -- comment
				$use_all_fields = true;
				break;
			}
		}
		$alter = array();
		$originals = array();
		foreach ($fields as $field) {
			if ($field[1]) {
				$alter[] = ($use_all_fields ? $field[1] : "ADD " . implode($field[1]));
				if ($field[0] != "") {
					$originals[$field[0]] = $field[1][0];
				}
			}
		}
		if (!$use_all_fields) {
			foreach ($alter as $val) {
				if (!queries("ALTER TABLE " . table($table) . " $val")) {
					return false;
				}
			}
			if ($table != $name && !queries("ALTER TABLE " . table($table) . " RENAME TO " . table($name))) {
				return false;
			}
		} elseif (!recreate_table($table, $name, $alter, $originals, $foreign, $auto_increment, array(), "", "", $engine, $comment)) {
			return false;
		}
		if ($auto_increment) {
			queries("BEGIN");
			queries("UPDATE sqlite_sequence SET seq = $auto_increment WHERE name = " . q($name)); // ignores error
			if (!connection()->affected_rows) {
				queries("INSERT INTO sqlite_sequence (name, seq) VALUES (" . q($name) . ", $auto_increment)");
			}
			queries("COMMIT");
		}
		return true;
	}

	/** Recreate table
	* @param string $table original name
	* @param string $name new name
	* @param list<list<string>> $fields [process_field()], empty to preserve
	* @param string[] $originals [$original => idf_escape($new_column)], empty to preserve
	* @param string[] $foreign [format_foreign_key()], empty to preserve
	* @param numeric-string|'' $auto_increment set auto_increment to this value, "" to preserve
	* @param list<array{string, string, list<string>|'DROP'}> $indexes [[$type, $name, $columns]], empty to preserve
	* @param string $drop_check name of the CHECK constraint to drop, its clause if unnamed
	* @param string $add_check CHECK constraint to add including CHECK and optionally CONSTRAINT name
	* @param ?string $comment table comment, null to preserve
	*/
	function recreate_table(
		string $table,
		string $name,
		array $fields,
		array $originals,
		array $foreign,
		string $auto_increment = "",
		$indexes = array(),
		string $drop_check = "",
		string $add_check = "",
		string $engine = "",
		?string $comment = null
	): bool {
		if ($table != "") {
			if (!$fields) {
				foreach (fields($table) as $key => $field) {
					if ($indexes) {
						$field["auto_increment"] = 0;
					}
					$fields[] = process_field($field, $field);
					$originals[$key] = idf_escape($key);
				}
			}
			$primary_key = false;
			foreach ($fields as $field) {
				if ($field[6]) {
					$primary_key = true;
				}
			}
			$drop_indexes = array();
			foreach ($indexes as $key => $val) {
				if ($val[2] == "DROP") {
					$drop_indexes[$val[1]] = true;
					unset($indexes[$key]);
				}
			}
			foreach (indexes($table) as $key_name => $index) {
				$columns = array();
				foreach ($index["columns"] as $key => $column) {
					if (!$originals[$column]) {
						continue 2;
					}
					$columns[] = $originals[$column] . ($index["descs"][$key] ? " DESC" : "");
				}
				if (!$drop_indexes[$key_name]) {
					if ($index["type"] != "PRIMARY" || !$primary_key) {
						$indexes[] = array($index["type"], $key_name, $columns);
					}
				}
			}
			foreach ($indexes as $key => $val) {
				if ($val[0] == "PRIMARY") {
					unset($indexes[$key]);
					$foreign[] = "  PRIMARY KEY (" . implode(", ", $val[2]) . ")";
				} elseif (preg_match('~^sqlite_autoindex_~', $val[1])) { // created by a UNIQUE constraint, the name is reserved
					unset($indexes[$key]);
					$foreign[] = "  UNIQUE (" . implode(", ", $val[2]) . ")";
				}
			}
			foreach (foreign_keys($table) as $key_name => $foreign_key) {
				foreach ($foreign_key["source"] as $key => $column) {
					if (!$originals[$column]) {
						continue 2;
					}
					$foreign_key["source"][$key] = idf_unescape($originals[$column]);
				}
				if (!isset($foreign[" $key_name"])) {
					$foreign[] = " " . format_foreign_key($foreign_key);
				}
			}
			queries("PRAGMA foreign_keys = 0"); // DROP TABLE would carry out ON DELETE actions of the referencing tables, the pragma is a no-op inside a transaction
			queries("PRAGMA legacy_alter_table = 1"); // RENAME TO would fail on triggers and views of other tables referencing the dropped table
			queries("BEGIN");
		}
		$changes = array();
		$comments = array(); // the comments are written as -- after the definitions
		foreach ($fields as $field) {
			if (preg_match('~GENERATED~', $field[3])) {
				unset($originals[array_search($field[0], $originals)]);
			}
			if (preg_match("~^ COMMENT ('.*')$~s", $field[5], $match)) { // process_field() uses the MySQL syntax
				$comments[count($changes)] = idf_unescape($match[1]);
			}
			unset($field[5]);
			$changes[] = "  " . implode($field);
		}
		$changes = array_merge($changes, array_values(array_filter($foreign))); // array_values() - the edited foreign keys have string keys, the commas below need positions
		foreach (driver()->checkConstraints($table) as $key => $check) {
			if ($key != $drop_check) {
				$changes[] = " " . ($key != $check ? " CONSTRAINT " . idf_escape($key) : "") . " CHECK ($check)";
			}
		}
		if ($add_check) {
			$changes[] = "  $add_check";
		}
		$temp_name = ($table != "" && $table == $name ? "adminer_$name" : $name);
		if ($table != "" && (!$engine || $comment === null)) {
			$status = table_status1($table);
			$engine = $engine ?: idx($status, "Engine");
			$comment = ($comment === null ? idx($status, "Comment", "") : $comment);
		}
		$line_comment = function ($text) {
			return ($text != "" ? " -- " . preg_replace('~[\r\n]+~', ' ', $text) : "");
		};
		$create = "CREATE TABLE " . table($temp_name) . " (" . $line_comment($comment) . "\n";
		foreach ($changes as $i => $change) {
			$create .= $change . ($i < count($changes) - 1 ? "," : "") . $line_comment(idx($comments, $i)) . "\n";
		}
		if (!queries("$create)" . ($engine != "table" && in_array($engine, driver()->engines()) ? " $engine" : ""))) {
			// implicit ROLLBACK to not overwrite connection()->error
			return false;
		}
		if ($table != "") {
			if (
				$originals && !queries("INSERT INTO " . table($temp_name) . " (" . implode(", ", $originals) . ") SELECT "
					. implode(", ", array_map('Adminer\idf_escape', array_keys($originals))) . " FROM " . table($table))
			) {
				return false;
			}
			$triggers = array();
			foreach (triggers($table) as $trigger_name => $timing_event) {
				$trigger = trigger($trigger_name, $table);
				$triggers[] = "CREATE TRIGGER " . idf_escape($trigger_name) . " " . implode(" ", $timing_event) . " ON " . table($name) . "\n$trigger[Statement]";
			}
			$auto_increment = $auto_increment ? "" : get_val("SELECT seq FROM sqlite_sequence WHERE name = " . q($table)); // if $auto_increment is set then it will be updated later
			if (
				!queries("DROP TABLE " . table($table)) // drop before creating indexes and triggers to allow using old names
				|| ($table == $name && !queries("ALTER TABLE " . table($temp_name) . " RENAME TO " . table($name)))
				|| !alter_indexes($name, $indexes)
			) {
				return false;
			}
			if ($auto_increment) {
				queries("UPDATE sqlite_sequence SET seq = $auto_increment WHERE name = " . q($name)); // ignores error
			}
			foreach ($triggers as $trigger) {
				if (!queries($trigger)) {
					return false;
				}
			}
			if (get_rows("PRAGMA foreign_key_check(" . table($name) . ")")) {
				connection()->error = "FOREIGN KEY constraint failed"; // the message of SQLite which checked the copied rows with foreign_keys enabled
				return false;
			}
			queries("COMMIT");
			// after a failure, the pragmas are left until the connection closes together with the implicit ROLLBACK
			queries("PRAGMA foreign_keys = 1");
			queries("PRAGMA legacy_alter_table = 0");
		}
		return true;
	}

	function index_sql(string $table, string $type, string $name, string $columns): string {
		return "CREATE $type " . ($type != "INDEX" ? "INDEX " : "")
			. idf_escape($name != "" ? $name : uniqid($table . "_"))
			. " ON " . table($table)
			. " $columns"
		;
	}

	function alter_indexes(string $table, $alter) {
		foreach ($alter as $primary) {
			if ($primary[0] == "PRIMARY") {
				return recreate_table($table, $table, array(), array(), array(), "", $alter);
			}
		}
		foreach (array_reverse($alter) as $val) {
			if (
				!queries($val[2] == "DROP"
				? "DROP INDEX " . idf_escape($val[1])
				: index_sql($table, $val[0], $val[1], "(" . implode(", ", $val[2]) . ")"))
			) {
				return false;
			}
		}
		return true;
	}

	function truncate_tables(array $tables): bool {
		return apply_queries("DELETE FROM", $tables);
	}

	function drop_views(array $views) {
		return apply_queries("DROP VIEW", $views);
	}

	function drop_tables(array $tables) {
		return apply_queries("DROP TABLE", $tables);
	}

	function move_tables(array $tables, array $views, string $target): bool {
		return false;
	}

	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array("Statement" => "BEGIN\n\t;\nEND");
		}
		$idf = '(?:[^`"\s]+|`[^`]*`|"[^"]*")+';
		$trigger_options = trigger_options();
		preg_match(
			"~^CREATE\\s+TRIGGER\\s*$idf\\s*(" . implode("|", $trigger_options["Timing"]) . ")\\s+([a-z]+)(?:\\s+OF\\s+($idf))?\\s+ON\\s*$idf\\s*(?:FOR\\s+EACH\\s+ROW\\s+)?(.*)~is",
			get_val("SELECT sql FROM sqlite_master WHERE type = 'trigger' AND name = " . q($name)),
			$match
		);
		if (!$match) {
			return array();
		}
		$of = $match[3];
		return array(
			"Timing" => strtoupper($match[1]),
			"Event" => strtoupper($match[2]) . ($of ? " OF" : ""),
			"Of" => idf_unescape($of),
			"Trigger" => $name,
			"Statement" => $match[4],
		);
	}

	function triggers(string $table): array {
		$return = array();
		$trigger_options = trigger_options();
		foreach (get_rows("SELECT * FROM sqlite_master WHERE type = 'trigger' AND tbl_name = " . q($table)) as $row) {
			preg_match('~^CREATE\s+TRIGGER\s*(?:[^`"\s]+|`[^`]*`|"[^"]*")+\s*(' . implode("|", $trigger_options["Timing"]) . ')\s*(.*?)\s+ON\b~i', $row["sql"], $match);
			$return[$row["name"]] = array($match[1], $match[2]);
		}
		return $return;
	}

	function trigger_options(): array {
		return array(
			"Timing" => array("BEFORE", "AFTER", "INSTEAD OF"),
			"Event" => array("INSERT", "UPDATE", "UPDATE OF", "DELETE"),
			"Type" => array("FOR EACH ROW"),
		);
	}

	function last_id($result): string {
		return get_val("SELECT LAST_INSERT_ROWID()");
	}

	function explain(Db $connection, string $query) {
		return $connection->query("EXPLAIN QUERY PLAN $query");
	}

	function found_rows(array $table_status, array $where) {
	}

	function types(bool $extensions = false): array {
		return array();
	}

	function create_sql(string $table, ?bool $auto_increment, string $style): string {
		$return = get_val("SELECT sql FROM sqlite_master WHERE type IN ('table', 'view') AND name = " . q($table));
		foreach (indexes($table) as $name => $index) {
			if ($name == '' || $index['type'] == 'FULLTEXT') { // FULLTEXT is the pseudo-index of an FTS table, it is a part of CREATE VIRTUAL TABLE
				continue;
			}
			$return .= ";\n\n" . index_sql($table, $index['type'], $name, "(" . implode(", ", array_map('Adminer\idf_escape', $index['columns'])) . ")");
		}
		return $return;
	}

	function truncate_sql(string $table): string {
		return "DELETE FROM " . table($table);
	}

	function use_sql(string $database, string $style = ""): string {
		return "";
	}

	function trigger_sql(string $table): string {
		return implode(get_vals("SELECT sql || ';;\n' FROM sqlite_master WHERE type = 'trigger' AND tbl_name = " . q($table)));
	}

	function show_variables(): array {
		$return = array();
		foreach (get_rows("PRAGMA pragma_list") as $row) {
			$name = $row["name"];
			if ($name != "pragma_list" && $name != "compile_options") {
				$return[$name] = array($name, '');
				foreach (get_rows("PRAGMA $name") as $row) {
					$return[$name][1] .= implode(", ", $row) . "\n";
				}
			}
		}
		return $return;
	}

	function show_status(): array {
		$return = array();
		foreach (get_vals("PRAGMA compile_options") as $option) {
			$return[] = explode("=", $option, 2) + array('', '');
		}
		return $return;
	}

	function convert_field(array $field) {
	}

	function unconvert_field(array $field, string $return): string {
		return $return;
	}

	function support(string $feature): bool {
		return preg_match('~^(check|columns|comment|database|drop_col|dump|fast_status|indexes|descidx|move_col|sql|status|table|transaction_ddl|trigger|variables|view|view_trigger)$~', $feature);
	}
}

?>
<?php
/**
* @author Jakub Cernohuby
* @author Vladimir Stastka
* @author Jakub Vrana
*/

add_driver("mssql", "MS SQL");

if (isset($_GET["mssql"])) {
	define('Adminer\DRIVER', "mssql");

	if (extension_loaded("sqlsrv") && $_GET["ext"] != "pdo") {
		class Db extends SqlDb {
			public $extension = "SQLSRV";
			public $timeout = 0; // seconds, limits the next query only
			private $link, $result, $warnings, $transaction = false;
			private $query_timeout = 0; // seconds set by timeout(), limits all queries

			private function get_error(): void {
				$this->error = "";
				foreach (sqlsrv_errors() as $error) {
					$this->errno = $error["code"];
					$this->error .= "$error[message]\n";
				}
				$this->error = rtrim($this->error);
			}

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				sqlsrv_configure("WarningsReturnAsErrors", 0); // a message from the server would stop sqlsrv_next_result(), e.g. between the result sets of sp_helpdb
				$connection_info = array("UID" => $username, "PWD" => $password, "CharacterSet" => "UTF-8", "ReturnDatesAsStrings" => true); // DateTime would lose fractional seconds and the offset
				if (isset($_GET["sql"]) && !self::$instance) {
					$connection_info["MultipleActiveResultSets"] = false; // MARS rolls back BEGIN TRANSACTION after each command, other pages and explain() need it
				}
				$ssl = adminer()->connectSsl();
				if (isset($ssl["Encrypt"])) {
					$connection_info["Encrypt"] = $ssl["Encrypt"];
				}
				if (isset($ssl["TrustServerCertificate"])) {
					$connection_info["TrustServerCertificate"] = $ssl["TrustServerCertificate"];
				}
				$db = adminer()->database();
				if ($db != "") {
					$connection_info["Database"] = $db;
				}
				$port = $server["port"];
				$this->link = @sqlsrv_connect($server["host"] . ($port ? ",$port" : ""), $connection_info);
				if ($this->link) {
					$info = sqlsrv_server_info($this->link);
					$this->server_info = $info['SQLServerVersion'];
				} else {
					$this->get_error();
				}
				return ($this->link ? '' : $this->error);
			}

			function quote(string $string): string {
				return unicode_prefix($string) . "'" . str_replace("'", "''", $string) . "'";
			}

			function select_db(string $database) {
				return $this->query(use_sql($database));
			}

			function query(string $query, bool $unbuffered = false) {
				$result = $this->execute($query); //! "Scrollable" => "keyset" unless $unbuffered
				$this->error = "";
				if (!$result) {
					$this->get_error();
					return false;
				}
				return $this->store_result($result);
			}

			function multi_query(string $query) {
				$this->result = $this->execute($query);
				$this->error = "";
				if (!$this->result) {
					$this->get_error();
					return false;
				}
				return true;
			}

			/** Send a query
			* @return resource|false
			*/
			private function execute(string $query) {
				return adminer()->executeQuery($query, function () use ($query) {
					return sqlsrv_query($this->link, $query, array(), $this->options());
				});
			}

			/** Get the options of sqlsrv_query() limiting the execution time
			* @return array{QueryTimeout: int}
			*/
			private function options(): array {
				$return = array("QueryTimeout" => ($this->timeout ?: $this->query_timeout)); // 0 - no limit
				$this->timeout = 0;
				return $return;
			}

			function timeout(int $ms): bool {
				$this->query_timeout = (int) ceil($ms / 1000); // QueryTimeout rejects a float
				return true;
			}

			function store_result($result = null) {
				if (!$result) {
					$result = $this->result;
				}
				if (!$result) {
					return false;
				}
				$this->warnings = sqlsrv_errors(SQLSRV_ERR_WARNINGS); // sqlsrv_field_metadata() discards them
				if (sqlsrv_field_metadata($result)) {
					return new Result($result);
				}
				$this->affected_rows = sqlsrv_rows_affected($result);
				return true;
			}

			function next_result(): bool {
				if (!$this->result) {
					return false;
				}
				$return = sqlsrv_next_result($this->result);
				if ($return === false) { // null is the end of the result sets, false is an error
					$this->get_error();
					$this->result = null; // report the error in the next iteration and stop there
					return true;
				}
				return !!$return;
			}

			/** Get the messages printed by the current result set
			* @return list<string>
			*/
			function warnings(): array {
				$return = array();
				foreach ((array) $this->warnings as $warning) {
					$return[] = $warning["message"];
				}
				return $return;
			}

			function inTransaction(): bool {
				return $this->transaction || (isset($_GET["sql"]) && get_val("SELECT @@TRANCOUNT", 0, $this)); // the extension doesn't know about BEGIN TRANSACTION typed in SQL command
			}

			/** Send a transaction command by the API
			* @param callable(resource): bool $function
			*/
			private function transaction_command(string $query, callable $function): bool {
				return adminer()->executeQuery($query, function () use ($function) {
					return $function($this->link);
				});
			}

			function begin(): bool {
				// BEGIN TRANSACTION sent as a separate query is rolled back at the end of its batch under MARS enabled by default
				$this->transaction = $this->transaction_command("BEGIN", 'sqlsrv_begin_transaction');
				if (!$this->transaction) {
					$this->get_error();
				}
				return $this->transaction;
			}

			function commit(): bool {
				if ($this->transaction && !$this->transaction_command("COMMIT", 'sqlsrv_commit')) { // the API refuses to commit a transaction not started by it
					$this->get_error();
					return false;
				}
				$this->transaction = false;
				return true;
			}

			function rollback(): bool {
				if (!$this->transaction && isset($_GET["sql"])) {
					return !!$this->query("IF @@TRANCOUNT > 0 ROLLBACK"); // BEGIN TRANSACTION typed in SQL command
				}
				if ($this->transaction && !$this->transaction_command("ROLLBACK", 'sqlsrv_rollback')) {
					$this->get_error();
					return false;
				}
				$this->transaction = false;
				return true;
			}
		}

		class Result {
			public $num_rows;
			private $result, $offset = 0, $fields;

			function __construct($result) {
				$this->result = $result;
				// $this->num_rows = sqlsrv_num_rows($result); // available only in scrollable results
			}

			function fetch_assoc() {
				return sqlsrv_fetch_array($this->result, SQLSRV_FETCH_ASSOC);
			}

			function fetch_row() {
				return sqlsrv_fetch_array($this->result, SQLSRV_FETCH_NUMERIC);
			}

			function fetch_field(): \stdClass {
				if (!$this->fields) {
					$this->fields = sqlsrv_field_metadata($this->result);
				}
				// ODBC type codes, https://learn.microsoft.com/sql/odbc/reference/appendixes/sql-data-types
				$types = array(
					-155 => "datetimeoffset", "time",
					-152 => "xml", "varbinary", "sql_variant", // -151 - geometry, geography and hierarchyid are returned as binary
					-11 => "uniqueidentifier", "ntext", "nvarchar", "nchar", "bit", "tinyint", "bigint", "image", "varbinary", "binary", "text",
					1 => "char", "numeric", "decimal", "int", "smallint", "float", "real", "float",
					12 => "varchar",
					91 => "date", "time", "datetime",
				);
				$field = $this->fields[$this->offset++];
				$return = new \stdClass;
				$return->name = $field["Name"];
				$return->native_type = idx($types, $field["Type"], "");
				return $return;
			}
		}

		function last_id($result): string {
			return (string) get_val("SELECT SCOPE_IDENTITY()"); // @@IDENTITY can return trigger INSERT; SCOPE_IDENTITY() is NULL if the table has no IDENTITY column
		}

		function explain(Db $connection, string $query) {
			$connection->query("SET SHOWPLAN_ALL ON");
			$return = $connection->query($query);
			$connection->query("SET SHOWPLAN_ALL OFF"); // connection is used also for indexes
			return $return;
		}

	} else {
		abstract class MssqlDb extends PdoDb {
			function quote(string $string): string {
				return unicode_prefix($string) . parent::quote($string);
			}

			function select_db(string $database) {
				// database selection is separated from the connection so dbname in DSN can't be used
				return $this->query(use_sql($database));
			}

			function lastInsertId() {
				return $this->pdo->lastInsertId();
			}

			function inTransaction(): bool {
				// PDO knows only the transactions started by it, not BEGIN TRANSACTION typed in SQL command
				return parent::inTransaction() || (isset($_GET["sql"]) && get_val("SELECT @@TRANCOUNT"));
			}

			function rollback(): bool {
				return (parent::inTransaction() || !isset($_GET["sql"]) ? parent::rollback() : !!$this->query("IF @@TRANCOUNT > 0 ROLLBACK"));
			}

			/** Get the messages printed by the current result set
			* @return list<string>
			*/
			function warnings(): array {
				/** @var PdoResult|bool */
				$result = $this->multi;
				if (!is_object($result)) {
					return array();
				}
				$error = $result->errorInfo(); // the messages are reported as a warning of the statement
				return array((string) $error[2]);
			}
		}

		function last_id($result): string {
			return connection()->lastInsertId();
		}

		function explain(Db $connection, string $query) {
		}

		if (extension_loaded("pdo_sqlsrv")) {
			class Db extends MssqlDb {
				public $extension = "PDO_SQLSRV";
				public $timeout = 0; // seconds, limits the next query only
				private $query_timeout = 0; // seconds set by timeout(), limits all queries

				function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
					$port = $server["port"];
					$dsn = "sqlsrv:Server=$server[host]" . ($port ? ",$port" : "")
						. (isset($_GET["sql"]) && !self::$instance ? ";MultipleActiveResultSets=0" : ""); // the same as in SQLSRV
					$ssl = adminer()->connectSsl();
					foreach (array("Encrypt", "TrustServerCertificate") as $key) {
						if (isset($ssl[$key])) {
							$dsn .= ";$key=" . ($ssl[$key] ? 1 : 0); // the DSN accepts only 1 and 0
						}
					}
					// without SQLSRV_ATTR_DIRECT_QUERY, the queries run through sp_prepexec, which reverts SET IDENTITY_INSERT after each of them
					return $this->dsn($dsn, $username, $password, array(\PDO::SQLSRV_ATTR_DIRECT_QUERY => true));
				}

				function query(string $query, bool $unbuffered = false) {
					if (!$this->timeout) {
						return parent::query($query, $unbuffered);
					}
					$this->pdo->setAttribute(\PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $this->timeout);
					$this->timeout = 0;
					$return = parent::query($query, $unbuffered);
					$this->pdo->setAttribute(\PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $this->query_timeout);
					return $return;
				}

				function timeout(int $ms): bool {
					$this->query_timeout = (int) ceil($ms / 1000); // the attribute rejects a float
					return $this->pdo->setAttribute(\PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $this->query_timeout);
				}
			}

		} elseif (extension_loaded("pdo_dblib")) {
			class Db extends MssqlDb {
				public $extension = "PDO_DBLIB";

				function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
					$port = $server["port"];
					$socket = $server["socket"];
					$options = array(
						1001 => 0, // PDO::DBLIB_ATTR_QUERY_TIMEOUT, any driver option limits queries to PDO::ATTR_TIMEOUT defaulting to 30 seconds and a timeout closes the connection
						1002 => true, // PDO::DBLIB_ATTR_STRINGIFY_UNIQUEIDENTIFIER available since PHP 7.0, without it uniqueidentifier is returned as 16 raw bytes
					);
					$return = $this->dsn("dblib:charset=utf8;host=$server[host]" . ($port != "" ? ";port=$port" : ($socket != "" ? ";unix_socket=$socket" : "")), $username, $password, $options);
					if (!$return) {
						// DB-Library turns these options off, a generated column or an indexed view can't be created without them
						$this->query("SET ANSI_NULLS, QUOTED_IDENTIFIER, CONCAT_NULL_YIELDS_NULL, ANSI_WARNINGS, ANSI_PADDING ON");
						// the extension doesn't support PDO::ATTR_SERVER_VERSION; SERVERPROPERTY() returns sql_variant, which it reads as an empty string
						$this->server_info = get_val("SELECT CAST(SERVERPROPERTY('ProductVersion') AS varchar(20))", 0, $this);
					}
					return $return;
				}
			}
		}
	}


	class Driver extends SqlDriver {
		static $extensions = array("SQLSRV", "PDO_SQLSRV", "PDO_DBLIB");
		static $jush = "mssql";

		static $serverSocket = true; // PDO_DBLIB

		public $insertFunctions = array("date|time" => "getdate");
		public $editFunctions = array(
			"int|decimal|real|float|money|datetime" => "+/-",
			"char|text" => "+",
		);

		public $functions = array("len", "lower", "round", "upper");
		public $grouping = array("avg", "count", "count distinct", "max", "min", "sum");
		public $generated = array("PERSISTED", "VIRTUAL");
		public $onActions = "NO ACTION|CASCADE|SET NULL|SET DEFAULT";
		public $inout = "|OUTPUT"; // T-SQL has no keyword for an input parameter

		function operators(?array $tableStatus): array {
			return array("=", "<", ">", "<=", ">=", "!=", "LIKE", "LIKE %%", "IN", "BETWEEN", "IS NULL", "NOT LIKE", "NOT IN", "IS NOT NULL");
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			if ($server == "") {
				$server = "localhost:1433";
			}
			return parent::connect($server, $username, $password);
		}

		function select(string $table, array $select, array $where, array $group, array $order = array(), int $limit = 1, ?int $page = 0, bool $print = false) {
			if ($page && !$order) {
				$order = array("(SELECT NULL)"); // OFFSET added by limit() requires ORDER BY
			}
			return parent::select($table, $select, $where, $group, $order, $limit, $page, $print);
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			$this->types = array(
				lang(36) => array(
					"tinyint" => 3, "smallint" => 5, "int" => 10, "bigint" => 20, "bit" => 1, "decimal" => 0, "numeric" => 0,
					"real" => 12, "float" => 53, "smallmoney" => 10, "money" => 20, "vector" => 0,
				),
				lang(37) => array("date" => 10, "smalldatetime" => 19, "datetime" => 23, "datetime2" => 19, "time" => 8, "datetimeoffset" => 26),
				lang(38) => array(
					"char" => 8000, "varchar" => 8000, "text" => 2147483647, "nchar" => 4000, "nvarchar" => 4000, "ntext" => 1073741823,
					"uniqueidentifier" => 36, "xml" => 2147483647, "json" => 2147483647, "sql_variant" => 8000, "hierarchyid" => 892,
				),
				lang(39) => array("binary" => 8000, "varbinary" => 8000, "image" => 2147483647),
				lang(41) => array("geometry" => 0, "geography" => 0),
			);
		}

		function types(): array {
			$unknown = $this->unknownTypes(); // before parent::types() which reads the filtered types
			return parent::types() + array_fill_keys($unknown, 0);
		}

		function structuredTypes(): array {
			$unknown = $this->unknownTypes();
			return array_merge(parent::structuredTypes(), $unknown);
		}

		/** Get the types of the server which Adminer doesn't know; drop the known types which the server doesn't have
		* @return list<string>
		*/
		private function unknownTypes(): array {
			static $return;
			if ($return === null) {
				$return = array();
				$types = array_flip(get_vals("SELECT name FROM sys.types WHERE is_user_defined = 0 ORDER BY name"));
				if ($types) {
					foreach ($this->types as $group => $group_types) {
						foreach ($group_types as $type => $length) {
							if (isset($types[$type])) {
								unset($types[$type]);
							} else {
								unset($this->types[$group][$type]);
							}
						}
						if (!$this->types[$group]) {
							unset($this->types[$group]);
						}
					}
					$return = array_keys($types);
				}
			}
			return $return;
		}

		function typeName(\stdClass $field): string {
			// PDO_SQLSRV reports the MS SQL type in sqlsrv:decl_type, its native_type is always "string"
			return idx((array) $field, 'sqlsrv:decl_type', parent::typeName($field));
		}

		function insertUpdate(string $table, array $rows, array $primary) {
			$fields = fields($table);
			$update = array();
			$where = array();
			$set = reset($rows);
			$columns = "c" . implode(", c", range(1, count($set)));
			$c = 0;
			$insert = array();
			foreach ($set as $key => $val) {
				$c++;
				$name = idf_unescape($key);
				if (!$fields[$name]["auto_increment"]) {
					$insert[$key] = "c$c";
				}
				if (isset($primary[$name])) {
					$where[] = "$key = c$c";
				} else {
					$update[] = "$key = c$c";
				}
			}
			$values = array();
			foreach ($rows as $set) {
				$values[] = "(" . implode(", ", $set) . ")";
			}
			if ($where) {
				$identity = queries("SET IDENTITY_INSERT " . table($table) . " ON");
				$return = queries(
					"MERGE " . table($table) . " USING (VALUES\n\t" . implode(",\n\t", $values) . "\n) AS source ($columns) ON " . implode(" AND ", $where) //! source, c1 - possible conflict
					. ($update ? "\nWHEN MATCHED THEN UPDATE SET " . implode(", ", $update) : "")
					// ; is mandatory
					. "\nWHEN NOT MATCHED THEN INSERT (" . implode(", ", array_keys($identity ? $set : $insert)) . ") VALUES (" . ($identity ? $columns : implode(", ", $insert)) . ");"
				);
				if ($identity) {
					queries("SET IDENTITY_INSERT " . table($table) . " OFF");
				}
			} else {
				$return = queries("INSERT INTO " . table($table) . " (" . implode(", ", array_keys($set)) . ") VALUES\n" . implode(",\n", $values));
			}
			return $return;
		}

		function begin() {
			remember_query("BEGIN TRANSACTION");
			return $this->conn->begin();
		}

		function slowQuery(string $query, int $timeout) {
			// the server has no execution time limit, LOCK_TIMEOUT limits only waiting for locks
			if ($this->conn->extension != "PDO_DBLIB") { // DB-Library closes the connection after a timeout, the following queries would fail
				$this->conn->timeout = $timeout;
				return $query;
			}
		}

		function convertSearch(string $idf, array $val, array $field): string {
			// these types support no comparison operator, not even LIKE, or accept no text value; the other types are converted implicitly
			// rowversion is compared with the value displayed in select
			return convert_field($field) ?: (preg_match('~^(bit|n?text|xml|json|vector|uniqueidentifier|sql_variant|hierarchyid|geography|geometry)$~', $field["type"])
				? "CAST($idf AS nvarchar(max))"
				: $idf
			);
		}

		function quoteBinary(string $s): string {
			return "0x" . bin2hex($s);
		}

		function warnings() {
			$return = array();
			foreach ($this->conn->warnings() as $message) {
				$message = trim(preg_replace('~^(\[[^]]+])+~', '', $message)); // the messages are prefixed by [Microsoft][ODBC Driver][SQL Server], sp_helpdb prints an empty one
				if ($message != "") {
					$return[] = $message;
				}
			}
			return nl_br(h(implode("\n", $return)));
		}

		function tableHelp(string $name, bool $is_view = false) {
			$links = array(
				"sys" => "catalog-views/sys-",
				"INFORMATION_SCHEMA" => "information-schema-views/",
			);
			$link = $links[get_schema()];
			if ($link) {
				return "relational-databases/system-$link" . preg_replace('~_~', '-', strtolower($name)) . "-transact-sql";
			}
		}

		function isSystem(string $db, string $schema = ""): bool {
			return ($schema != ""
				// the fixed schemas present in every database, dbo is the default user schema
				? information_schema($db, $schema) || preg_match('~^(guest|db_(owner|accessadmin|securityadmin|ddladmin|backupoperator|(deny)?data(reader|writer)))$~', $schema)
				: in_array($db, array("master", "tempdb", "model", "msdb"))
			);
		}
	}



	/** Get the N prefix of a string literal holding a non-ASCII character */
	function unicode_prefix(string $string): string {
		return (strlen($string) != utf8_length($string) ? "N" : ""); // the prefix is not used always because comparing a varchar column with an nvarchar value prevents using an index
	}

	function idf_escape(string $idf): string {
		return "[" . str_replace("]", "]]", $idf) . "]";
	}

	function table(string $idf): string {
		return ($_GET["ns"] != "" ? idf_escape($_GET["ns"]) . "." : "") . idf_escape($idf);
	}

	function get_databases(bool $flush): array {
		return get_vals("SELECT name FROM sys.databases WHERE name NOT IN ('master', 'tempdb', 'model', 'msdb')");
	}

	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return ($offset
			? " $query$where$separator" . "OFFSET $offset ROWS FETCH NEXT $limit ROWS ONLY"
			: ($limit ? " TOP ($limit)" : "") . " $query$where" // OFFSET doesn't work in DELETE and UPDATE
		);
	}

	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return limit($query, $where, 1, 0, $separator);
	}

	function db_collation(string $db, array $collations): ?string {
		static $return; // the database list asks for each database
		if ($return === null) {
			$return = get_key_vals("SELECT name, collation_name FROM sys.databases");
		}
		return $return[$db];
	}

	function logged_user(): string {
		return get_val("SELECT SUSER_NAME()");
	}

	function tables_list(): array {
		return get_key_vals("SELECT name, type_desc FROM sys.all_objects WHERE schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND type IN ('S', 'U', 'V') ORDER BY name");
	}

	function count_tables(array $databases): array {
		$return = array();
		foreach ($databases as $db) {
			connection()->select_db($db);
			$return[$db] = get_val("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES");
		}
		return $return;
	}

	function table_status(string $name = "", bool $fast = false): array {
		$return = array();
		$sizes = array();
		// a page is 8 KB; sys.dm_db_partition_stats requires the VIEW DATABASE STATE permission so sizes are optional
		foreach (
			($fast ? array() : get_rows("SELECT object_id, SUM(CASE WHEN index_id < 2 THEN row_count ELSE 0 END) AS [Rows],
SUM(CASE WHEN index_id < 2 THEN used_page_count ELSE 0 END) * 8192 AS Data_length,
SUM(CASE WHEN index_id > 1 THEN used_page_count ELSE 0 END) * 8192 AS Index_length,
SUM(reserved_page_count - used_page_count) * 8192 AS Data_free
FROM sys.dm_db_partition_stats" . ($name != "" ? "
WHERE object_id = OBJECT_ID(" . q(table($name)) . ")" : "") . "
GROUP BY object_id", null, "")) as $row
		) {
			$object_id = $row["object_id"];
			unset($row["object_id"]);
			$sizes[$object_id] = $row;
		}
		foreach (
			get_rows("SELECT ao.object_id, ao.name AS Name, ao.type_desc AS Engine,
	(SELECT cast(value as varchar(max)) FROM fn_listextendedproperty('MS_Description', 'SCHEMA', schema_name(schema_id), 'TABLE', ao.name, null, null)) AS Comment,
	CASE WHEN EXISTS (SELECT 1 FROM sys.indexes i WHERE i.object_id = ao.object_id AND i.is_disabled = 1) THEN 1 END AS invalid_index
FROM sys.all_objects AS ao
WHERE schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND type IN ('S', 'U', 'V') " . ($name != "" ? "AND name = " . q($name) : "ORDER BY name")) as $row
		) {
			$object_id = $row["object_id"];
			unset($row["object_id"]);
			$return[$row["Name"]] = $row + idx($sizes, $object_id, array());
		}
		return $return;
	}

	function is_view(array $table_status): bool {
		return $table_status["Engine"] == "VIEW";
	}

	function fk_support(array $table_status): bool {
		return true;
	}

	/** Get the length of a column or of a routine parameter */
	function type_length(string $type, array $row): string {
		return (preg_match("~char|binary~", $type)
			? ($row["max_length"] == -1 ? "max" : intval($row["max_length"]) / ($type[0] == 'n' ? 2 : 1)) // -1 - varchar(max), the other types report it too
			: ($type == "decimal"
				? "$row[precision],$row[scale]"
				: (preg_match('~^(datetime2|datetimeoffset|time)$~', $type)
					? $row["scale"] // the number of fractional seconds digits, 7 by default
					: ($type == "vector" ? (intval($row["max_length"]) - 8) / 4 : "") // a dimension takes 4 bytes, the header 8
				)
			)
		);
	}

	function fields(string $table): array {
		$comments = get_key_vals("SELECT objname, cast(value as varchar(max)) FROM fn_listextendedproperty('MS_DESCRIPTION', 'schema', " . q(get_schema())
			. ", 'table', " . q($table) . ", 'column', NULL)");
		$return = array();
		$table_id = get_val("SELECT object_id FROM sys.all_objects WHERE schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND type IN ('S', 'U', 'V') AND name = " . q($table));
		// only a user-defined type is replaced by its base type, a system type is stored under the id of another one, e.g. vector under varbinary
		foreach (
			get_rows("SELECT c.max_length, c.precision, c.scale, c.name, c.is_nullable, c.is_identity, c.collation_name,
	COALESCE(bt.name, t.name) type, d.definition [default], d.name default_constraint, i.is_primary_key
FROM sys.all_columns c
JOIN sys.types t ON c.user_type_id = t.user_type_id
LEFT JOIN sys.types bt ON t.system_type_id = bt.user_type_id AND t.is_user_defined = 1
LEFT JOIN sys.default_constraints d ON c.default_object_id = d.object_id
LEFT JOIN sys.index_columns ic ON c.object_id = ic.object_id AND c.column_id = ic.column_id
LEFT JOIN sys.indexes i ON ic.object_id = i.object_id AND ic.index_id = i.index_id
WHERE c.object_id = " . q($table_id)) as $row
		) {
			$type = $row["type"];
			$length = type_length($type, $row);
			// the definition is wrapped in (), a number in (())
			$default = $row["default"];
			$default_sql = false;
			if (preg_match("~^\\(N?('(?:[^']|'')*')\\)$~s", $default, $match)) {
				$default = idf_unescape($match[1]);
			} elseif (preg_match('~^\(\(([-+]?[\d.]+)\)\)$~', $default, $match)) {
				$default = $match[1];
			} elseif ($default !== null) {
				$default = preg_replace('~^\((.*)\)$~s', '\1', $default);
				$default_sql = true;
			}
			$return[$row["name"]] = array(
				"field" => $row["name"],
				"full_type" => $type . ($length != "" ? "($length)" : ""),
				"type" => $type,
				"length" => $length,
				"default" => $default,
				"default_sql" => $default_sql,
				"default_constraint" => $row["default_constraint"],
				"null" => $row["is_nullable"],
				"auto_increment" => $row["is_identity"],
				"collation" => $row["collation_name"],
				"privileges" => ($type == "timestamp" // rowversion can't be inserted or updated
					? array("select" => 1, "where" => 1, "order" => 1)
					: array("insert" => 1, "select" => 1, "update" => 1, "where" => 1, "order" => 1)
				),
				"primary" => $row["is_primary_key"],
				"comment" => $comments[$row["name"]],
			);
		}
		foreach (get_rows("SELECT * FROM sys.computed_columns WHERE object_id = " . q($table_id)) as $row) {
			$return[$row["name"]]["generated"] = ($row["is_persisted"] ? "PERSISTED" : "VIRTUAL");
			$return[$row["name"]]["default"] = $row["definition"];
		}
		return $return;
	}

	function indexes(string $table, ?Db $connection2 = null): array {
		$return = array();
		// sp_statistics doesn't return information about primary key
		foreach (
			get_rows("SELECT i.name, key_ordinal, is_unique, is_primary_key, is_disabled, c.name AS column_name, is_descending_key
FROM sys.indexes i
INNER JOIN sys.index_columns ic ON i.object_id = ic.object_id AND i.index_id = ic.index_id
INNER JOIN sys.columns c ON ic.object_id = c.object_id AND ic.column_id = c.column_id
WHERE OBJECT_NAME(i.object_id) = " . q($table), $connection2) as $row
		) {
			$name = $row["name"];
			$return[$name]["type"] = ($row["is_primary_key"] ? "PRIMARY" : ($row["is_unique"] ? "UNIQUE" : "INDEX"));
			$return[$name]["lengths"] = array();
			$return[$name]["invalid"] = !!$row["is_disabled"]; // ALTER INDEX ... DISABLE, a unique one doesn't enforce uniqueness
			$return[$name]["columns"][$row["key_ordinal"]] = $row["column_name"];
			$return[$name]["descs"][$row["key_ordinal"]] = ($row["is_descending_key"] ? '1' : null);
		}
		return $return;
	}

	function view(string $name): array {
		return array("select" => preg_replace(
			'~^(?:[^[]|\[[^]]*])*\s+AS\s+~isU',
			'',
			get_val("SELECT VIEW_DEFINITION FROM INFORMATION_SCHEMA.VIEWS WHERE TABLE_SCHEMA = SCHEMA_NAME() AND TABLE_NAME = " . q($name))
		));
	}

	function collations(): array {
		$return = array();
		foreach (get_vals("SELECT name FROM fn_helpcollations()") as $collation) {
			$return[preg_replace('~_.*~', '', $collation)][] = $collation;
		}
		return $return;
	}

	function information_schema(string $db, string $schema = ""): bool {
		return in_array($schema != "" ? $schema : get_schema(), array("INFORMATION_SCHEMA", "sys"));
	}

	function error(): string {
		return nl_br(h(preg_replace('~^(\[[^]]*])+~m', '', connection()->error)));
	}

	function create_database(string $db, string $collation) {
		return queries("CREATE DATABASE " . idf_escape($db) . (preg_match('~^[a-z0-9_]+$~i', $collation) ? " COLLATE $collation" : ""));
	}

	function drop_databases(array $databases): bool {
		return !!queries("DROP DATABASE " . implode(", ", array_map('Adminer\idf_escape', $databases)));
	}

	function rename_database(string $name, string $collation): bool {
		if (preg_match('~^[a-z0-9_]+$~i', $collation)) {
			queries("ALTER DATABASE " . idf_escape(DB) . " COLLATE $collation");
		}
		queries("ALTER DATABASE " . idf_escape(DB) . " MODIFY NAME = " . idf_escape($name));
		return true; //! false negative "The database name 'test2' has been set."
	}

	function auto_increment(): string {
		return " IDENTITY" . ($_POST["Auto_increment"] != "" ? "(" . number($_POST["Auto_increment"]) . ",1)" : "") . " PRIMARY KEY";
	}

	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$alter = array();
		$comments = array();
		$orig_fields = fields($table);
		foreach ($fields as $field) {
			$column = idf_escape($field[0]);
			$val = $field[1];
			if (!$val) {
				$alter["DROP"][] = " COLUMN $column";
			} else {
				$orig_comment = idx($orig_fields[$field[0]], "comment");
				if ($val[5] != ($orig_comment != "" ? " COMMENT " . q($orig_comment) : "")) {
					$comments[idf_unescape($val[0])] = array($orig_comment != "", substr($val[5], 9)); // 9 - strlen(" COMMENT ")
				}
				unset($val[5]);
				if (preg_match('~ AS ~', $val[3])) {
					unset($val[1], $val[2]);
				}
				if ($field[0] == "") {
					$alter["ADD"][] = "\n  " . implode("", $val) . ($table == "" ? str_replace(" FOREIGN KEY ($val[0])", "", $foreign[$val[0]]) : ""); // the column constraint can't list the columns
				} else {
					$default = $val[3];
					unset($val[3]); // default values are set separately
					unset($val[6]); //! identity can't be removed
					if ($column != $val[0]) {
						queries("EXEC sp_rename " . q(table($table) . ".$column") . ", " . q(idf_unescape($val[0])) . ", 'COLUMN'");
					}
					$alter["ALTER COLUMN " . implode("", $val)][] = "";
					$orig_field = $orig_fields[$field[0]];
					if (default_value($orig_field) != $default) {
						if ($orig_field["default"] !== null) {
							$alter["DROP"][] = " " . idf_escape($orig_field["default_constraint"]);
						}
						if ($default) {
							$alter["ADD"][] = "\n $default FOR $column";
						}
					}
				}
			}
		}
		if ($table == "") {
			$add = (array) $alter["ADD"];
			foreach ($foreign as $key => $val) {
				if (!is_string($key)) { // string keys hold the foreign keys of a column, appended to it above
					$add[] = "\n$val";
				}
			}
			if (!queries("CREATE TABLE " . table($name) . " (" . implode(",", $add) . "\n)")) {
				return false;
			}
		} else {
			if ($table != $name) {
				queries("EXEC sp_rename " . q(table($table)) . ", " . q($name));
			}
			if ($foreign) {
				$alter[""] = $foreign;
			}
			foreach ($alter as $key => $val) {
				if (!queries("ALTER TABLE " . table($name) . " $key" . implode(",", $val))) {
					return false;
				}
			}
		}
		$property = "@name = N'MS_Description', @level0type = N'Schema', @level0name = " . q(get_schema()) . ", @level1type = N'Table', @level1name = " . q($name);
		foreach ($comments as $key => $val) {
			list($drop, $comment2) = $val;
			$property2 = "$property, @level2type = N'Column', @level2name = " . q($key);
			if ($drop) {
				queries("EXEC sp_dropextendedproperty $property2");
			}
			if ($comment2 != "") {
				queries("EXEC sp_addextendedproperty $property2, @value = $comment2");
			}
		}
		if ($comment !== null) {
			if (idx(table_status1($name), "Comment") != "") {
				queries("EXEC sp_dropextendedproperty $property");
			}
			if ($comment != "") {
				queries("EXEC sp_addextendedproperty $property, @value = " . q($comment));
			}
		}
		return true;
	}

	function alter_indexes(string $table, $alter) {
		$index = array();
		$drop = array();
		$queries = array();
		foreach ($alter as $val) {
			if ($val[2] == "DROP") {
				if (
					$val[0] == "PRIMARY"
					|| ($val[0] == "UNIQUE" && get_val("SELECT is_unique_constraint FROM sys.indexes WHERE object_id = OBJECT_ID(" . q(table($table)) . ") AND name = " . q($val[1])))
				) {
					$drop[] = idf_escape($val[1]);
				} else {
					$index[] = idf_escape($val[1]) . " ON " . table($table);
				}
			} else {
				$queries[] = ($val[0] != "PRIMARY"
					? "CREATE $val[0] " . ($val[0] != "INDEX" ? "INDEX " : "") . idf_escape($val[1] != "" ? $val[1] : uniqid($table . "_")) . " ON " . table($table)
					: "ALTER TABLE " . table($table) . " ADD PRIMARY KEY"
				) . " (" . implode(", ", $val[2]) . ")";
			}
		}
		// drop first, a changed index keeps its name
		if ($drop) {
			array_unshift($queries, "ALTER TABLE " . table($table) . " DROP " . implode(", ", $drop));
		}
		if ($index) {
			array_unshift($queries, "DROP INDEX " . implode(", ", $index));
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		return true;
	}

	function found_rows(array $table_status, array $where) {
	}

	function foreign_keys(string $table): array {
		$return = array();
		$on_actions = array("CASCADE", "NO ACTION", "SET NULL", "SET DEFAULT");
		$schema = get_schema();
		foreach (get_rows("EXEC sp_fkeys @fktable_name = " . q($table) . ", @fktable_owner = " . q($schema)) as $row) {
			$foreign_key = &$return[$row["FK_NAME"]];
			// sp_fkeys always returns the database and the schema, the other drivers leave them empty for the current ones
			$foreign_key["db"] = ($row["PKTABLE_QUALIFIER"] == DB ? "" : $row["PKTABLE_QUALIFIER"]);
			$foreign_key["ns"] = ($row["PKTABLE_OWNER"] == $schema ? "" : $row["PKTABLE_OWNER"]);
			$foreign_key["table"] = $row["PKTABLE_NAME"];
			$foreign_key["on_update"] = $on_actions[$row["UPDATE_RULE"]];
			$foreign_key["on_delete"] = $on_actions[$row["DELETE_RULE"]];
			$foreign_key["source"][] = $row["FKCOLUMN_NAME"];
			$foreign_key["target"][] = $row["PKCOLUMN_NAME"];
		}
		return $return;
	}

	function truncate_tables(array $tables): bool {
		return apply_queries("TRUNCATE TABLE", $tables);
	}

	function drop_views(array $views) {
		return queries("DROP VIEW " . implode(", ", array_map('Adminer\table', $views)));
	}

	function drop_tables(array $tables) {
		return queries("DROP TABLE " . implode(", ", array_map('Adminer\table', $tables)));
	}

	function move_tables(array $tables, array $views, string $target): bool {
		return apply_queries("ALTER SCHEMA " . idf_escape($target) . " TRANSFER", array_merge($tables, $views));
	}

	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array();
		}
		$rows = get_rows(
			"SELECT s.name [Trigger],
CASE WHEN OBJECTPROPERTY(s.id, 'ExecIsInsertTrigger') = 1 THEN 'INSERT'
	WHEN OBJECTPROPERTY(s.id, 'ExecIsUpdateTrigger') = 1 THEN 'UPDATE'
	WHEN OBJECTPROPERTY(s.id, 'ExecIsDeleteTrigger') = 1 THEN 'DELETE' END [Event],
CASE WHEN OBJECTPROPERTY(s.id, 'ExecIsInsteadOfTrigger') = 1 THEN 'INSTEAD OF' ELSE 'AFTER' END [Timing],
c.text
FROM sysobjects s
JOIN syscomments c ON s.id = c.id
WHERE s.xtype = 'TR' AND s.name = " . q($name)
		); // triggers are not schema-scoped
		$return = reset($rows);
		if ($return) {
			$return["Statement"] = preg_replace('~^.+\s+AS\s+~isU', '', $return["text"]); //! identifiers, comments
		}
		return ($return ?: array());
	}

	function triggers(string $table): array {
		$return = array();
		foreach (
			get_rows("SELECT sys1.name,
CASE WHEN OBJECTPROPERTY(sys1.id, 'ExecIsInsertTrigger') = 1 THEN 'INSERT'
	WHEN OBJECTPROPERTY(sys1.id, 'ExecIsUpdateTrigger') = 1 THEN 'UPDATE'
	WHEN OBJECTPROPERTY(sys1.id, 'ExecIsDeleteTrigger') = 1 THEN 'DELETE' END [Event],
CASE WHEN OBJECTPROPERTY(sys1.id, 'ExecIsInsteadOfTrigger') = 1 THEN 'INSTEAD OF' ELSE 'AFTER' END [Timing]
FROM sysobjects sys1
JOIN sysobjects sys2 ON sys1.parent_obj = sys2.id
WHERE sys1.xtype = 'TR' AND sys2.name = " . q($table)) as $row
		) { // triggers are not schema-scoped
			$return[$row["name"]] = array($row["Timing"], $row["Event"]);
		}
		return $return;
	}

	function trigger_options(): array {
		return array(
			"Timing" => array("AFTER", "INSTEAD OF"),
			"Event" => array("INSERT", "UPDATE", "DELETE"),
			"Type" => array("AS"),
		);
	}

	function routine(string $name, string $type): array {
		// sys.sql_modules holds the whole definition, syscomments and INFORMATION_SCHEMA.ROUTINES truncate it to 4000 characters
		$definition = get_val("SELECT m.definition
FROM sys.objects o
JOIN sys.sql_modules m ON m.object_id = o.object_id
WHERE o.schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND o.name = " . q($name) . " AND o.type = " . q($type == "PROCEDURE" ? "P" : "FN"));
		if (!$definition) { // the definition is NULL if the routine is created WITH ENCRYPTION
			return array();
		}
		preg_match('~^((?:[^[]|\[[^]]*])*\s+AS\s+)(?=\S)(.*)\z~isU', $definition, $match); //! comments; (?=\S) - all whitespace with U
		$header = $match[1];
		$return = array("definition" => $match[2], "fields" => array());
		foreach (
			get_rows("SELECT p.name, TYPE_NAME(p.user_type_id) [type], p.max_length, p.precision, p.scale, p.is_output
FROM sys.parameters p
JOIN sys.objects o ON p.object_id = o.object_id
WHERE o.schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND o.name = " . q($name) . "
ORDER BY p.parameter_id") as $row
		) {
			$field_type = $row["type"];
			$length = type_length($field_type, $row);
			$field = array(
				"field" => preg_replace('~^@~', '', $row["name"]), // the parameters are prefixed by @
				"type" => $field_type,
				"length" => $length,
				"full_type" => $field_type . ($length != "" ? "($length)" : ""),
				"null" => true,
				"inout" => ($row["is_output"] ? "OUTPUT" : ""),
				// sys.parameters has the default only for CLR routines, T-SQL allows only a constant or NULL
				"default" => ($row["name"] != "" && preg_match('~' . preg_quote($row["name"], "~") . '\s(?:[^=,(\'@]|\([^)]*\))*=\s*(N?\'(?:[^\']|\'\')*+\'|[-+]?[\w.]+)~i', $header, $match)
					? $match[1]
					: null
				),
			);
			if ($field["field"] == "") {
				$return["returns"] = $field; // the return value of a function has no name
			} else {
				$return["fields"][] = $field;
			}
		}
		return $return;
	}

	function routines(): array {
		// the other routines, e.g. table-valued functions, can't be expressed by the form
		return get_rows("SELECT o.name SPECIFIC_NAME, o.name ROUTINE_NAME,
	CASE o.type WHEN 'P' THEN 'PROCEDURE' ELSE 'FUNCTION' END ROUTINE_TYPE, TYPE_NAME(p.user_type_id) DTD_IDENTIFIER
FROM sys.objects o
LEFT JOIN sys.parameters p ON o.object_id = p.object_id AND p.parameter_id = 0
WHERE o.schema_id = SCHEMA_ID(" . q(get_schema()) . ") AND o.type IN ('P', 'FN')
ORDER BY o.name");
	}

	function routine_languages(): array {
		return array(); // T-SQL routines have no LANGUAGE clause
	}

	function routine_options(string $routine): array {
		return array(); // the characteristics are a part of the header stripped by routine()
	}

	function routine_id(string $name, array $row): string {
		return table($name); // routines are not overloaded
	}

	function schemas(): array {
		return get_vals("SELECT name FROM sys.schemas");
	}

	function get_schema(): string {
		if ($_GET["ns"] != "") {
			return $_GET["ns"];
		}
		return get_val("SELECT SCHEMA_NAME()");
	}

	function set_schema(string $schema, ?Db $connection2 = null): bool {
		$_GET["ns"] = $schema;
		// the default schema is not changed because ALTER USER is permanent, the schema is only checked
		return !!get_val("SELECT 1 FROM sys.schemas WHERE name = " . q($schema), 0, $connection2);
	}

	function schema_comment(string $schema): string {
		return (string) get_val("SELECT CAST(value AS nvarchar(max)) FROM fn_listextendedproperty('MS_Description', 'SCHEMA', " . q($schema) . ", NULL, NULL, NULL, NULL)");
	}

	function set_schema_comment(string $schema, string $comment): bool {
		$property = "@name = N'MS_Description', @level0type = N'Schema', @level0name = " . q($schema);
		return (schema_comment($schema) == "" || queries("EXEC sp_dropextendedproperty $property"))
			&& ($comment == "" || queries("EXEC sp_addextendedproperty $property, @value = " . q($comment)))
		;
	}

	function create_sql(string $table, ?bool $auto_increment, string $style): string {
		$status = table_status1($table);
		if (is_view($status)) {
			$view = view($table);
			return "CREATE VIEW " . table($table) . " AS $view[select]";
		}
		$property = "EXEC sp_addextendedproperty @name = N'MS_Description', @level0type = N'Schema', @level0name = " . q(get_schema()) . ", @level1type = N'Table', @level1name = " . q($table);
		$comments = ($status["Comment"] != "" ? ";\n\n$property, @value = " . q($status["Comment"]) : "");
		$fields = array();
		$primary = false;
		foreach (fields($table) as $name => $field) {
			$val = process_field($field, $field);
			if ($val[6]) {
				$primary = true;
			}
			unset($val[5]); // comments are set separately
			if ($field["generated"]) {
				unset($val[1], $val[2]); // a computed column has no type and nullability
			}
			$fields[] = implode("", $val);
			if ($field["comment"] != "") {
				$comments .= ";\n\n$property, @level2type = N'Column', @level2name = " . q($name) . ", @value = " . q($field["comment"]);
			}
		}
		foreach (indexes($table) as $name => $index) {
			if (!$primary || $index["type"] != "PRIMARY") {
				$columns = array();
				foreach ($index["columns"] as $key => $val) {
					$columns[] = idf_escape($val) . ($index["descs"][$key] ? " DESC" : "");
				}
				$name = idf_escape($name);
				$fields[] = ($index["type"] == "INDEX" ? "INDEX $name" : "CONSTRAINT $name " . ($index["type"] == "UNIQUE" ? "UNIQUE" : "PRIMARY KEY")) . " (" . implode(", ", $columns) . ")";
			}
		}
		foreach (driver()->checkConstraints($table) as $name => $check) {
			$fields[] = "CONSTRAINT " . idf_escape($name) . " CHECK ($check)";
		}
		return "CREATE TABLE " . table($table) . " (\n\t" . implode(",\n\t", $fields) . "\n)$comments";
	}

	function foreign_keys_sql(string $table): string {
		$fields = array();
		foreach (foreign_keys($table) as $foreign) {
			$fields[] = ltrim(format_foreign_key($foreign));
		}
		return ($fields ? "ALTER TABLE " . table($table) . " ADD\n\t" . implode(",\n\t", $fields) . ";\n\n" : "");
	}

	function truncate_sql(string $table): string {
		return "TRUNCATE TABLE " . table($table);
	}

	function use_sql(string $database, string $style = ""): string {
		return "USE " . idf_escape($database);
	}

	/** Get SQL commands creating the exported schema
	* @param 'DROP+CREATE'|'CREATE' $style
	*/
	function use_schema_sql(string $schema, string $style): string {
		// there is nothing like search_path to select the schema, the names are qualified
		// CREATE SCHEMA must be the only command in a batch and it has no IF NOT EXISTS, dbo exists always
		$name = idf_escape($schema);
		$create = "EXEC(" . q("CREATE SCHEMA $name") . ")";
		$comment = schema_comment($schema);
		if ($comment != "") {
			// sp_addextendedproperty fails if the comment exists so it is set only in a new schema; no semicolons inside the block which the import would split
			$create = "BEGIN\n$create\nEXEC sp_addextendedproperty @name = N'MS_Description', @level0type = N'Schema', @level0name = " . q($schema) . ", @value = " . q($comment) . "\nEND";
		}
		return ($style == "DROP+CREATE" ? "DROP SCHEMA IF EXISTS $name;\n" : "") . "IF SCHEMA_ID(" . q($schema) . ") IS NULL $create";
	}

	function trigger_sql(string $table): string {
		$return = "";
		foreach (triggers($table) as $name => $trigger) {
			$return .= create_trigger(" ON " . table($table), trigger($name, $table)) . ";";
		}
		return $return;
	}

	function convert_field(array $field) {
		if ($field["type"] == "timestamp") {
			// rowversion as 0x and 16 hexadecimal digits, style 1 is ignored without converting to binary first
			return "CONVERT(varchar(18), CONVERT(binary(8), " . idf_escape($field["field"]) . "), 1)";
		}
	}

	function unconvert_field(array $field, string $return): string {
		return ($field["type"] == "timestamp" ? "CONVERT(binary(8), $return, 1)" : $return);
	}

	function support(string $feature): bool {
		return preg_match(
			'~^(check|comment|columns|database|drop_col|dump|fast_status|indexes|descidx|procedure|routine|routine_default|scheme|sql|table|transaction_ddl|trigger|view|view_trigger)$~',
			$feature
		);
	}
}

?>
<?php
add_driver("oracle", "Oracle");

if (isset($_GET["oracle"])) {
	define('Adminer\DRIVER', "oracle");

	/** Join the server name to the Easy Connect syntax: host:port/service
	* @param Server $server
	*/
	function easy_connect(array $server): string {
		return url_host($server["host"]) . ($server["port"] != "" ? ":$server[port]" : "") . $server["path"];
	}

	if (extension_loaded("oci8") && $_GET["ext"] != "pdo") {
		class Db extends SqlDb {
			public $extension = "OCI8";
			/** @var int */ public $error_offset = 0; // byte offset of the last error in the query, PDO_OCI doesn't report it
			public $timeout = 0; // seconds, limits the next query only
			private $link, $transaction = false;
			private $query_timeout = 0; // milliseconds set by timeout(), limits all queries

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$this->link = @oci_new_connect($username, $password, easy_connect($server), "AL32UTF8");
				if ($this->link) {
					$this->server_info = oci_server_version($this->link);
					return '';
				}
				$error = oci_error();
				return ($error ? $error["message"] : lang(32)); // oci_error() returns false if the client library is not set up
			}

			function quote(string $string): string {
				return "'" . str_replace("'", "''", $string) . "'";
			}

			function select_db(string $database) {
				return $this->query("ALTER SESSION SET CURRENT_SCHEMA = " . idf_escape($database));
			}

			function query(string $query, bool $unbuffered = false) {
				$result = oci_parse($this->link, $query);
				$this->error = "";
				$this->error_offset = 0;
				if (!$result) {
					$error = oci_error($this->link);
					$this->errno = $error["code"];
					$this->error = $error["message"];
					return false;
				}
				$timeout = $this->timeout;
				$query_timeout = $this->query_timeout; // timeout() overwrites it
				if ($timeout) {
					$this->timeout = 0;
					$this->timeout(1000 * $timeout);
				}
				$errors = array();
				$return = adminer()->executeQuery($query, function () use ($result, &$errors) {
					$errors = php_errors(function () use ($result, &$return) {
						$return = oci_execute($result, ($this->transaction ? OCI_NO_AUTO_COMMIT : OCI_COMMIT_ON_SUCCESS));
					});
					return $return;
				});
				if ($timeout) {
					$this->timeout($query_timeout);
				}
				if ($errors) {
					$this->error = end($errors);
				}
				if (!$return) {
					$error = oci_error($result);
					$this->error_offset = ($error ? $error["offset"] : 0);
				}
				if ($return) {
					if (oci_num_fields($result)) {
						return new Result($result);
					}
					$this->affected_rows = oci_num_rows($result);
					oci_free_statement($result);
				}
				return $return;
			}

			function timeout(int $ms): bool {
				$this->query_timeout = $ms;
				return function_exists('oci_set_call_timeout') && oci_set_call_timeout($this->link, $ms); // available since PHP 7.2.13
			}

			function inTransaction(): bool {
				return $this->transaction;
			}

			function begin(): bool {
				$this->transaction = true; // the first command starts the transaction, oci_execute() only must not commit it
				return true;
			}

			function commit(): bool {
				return $this->end_transaction($this->transaction_command("COMMIT", 'oci_commit'));
			}

			function rollback(): bool {
				return $this->end_transaction($this->transaction_command("ROLLBACK", 'oci_rollback')); // succeeds also without a transaction
			}

			/** Send a transaction command by the API
			* @param callable(resource): bool $function
			*/
			private function transaction_command(string $query, callable $function): bool {
				return adminer()->executeQuery($query, function () use ($function) {
					return @$function($this->link);
				});
			}

			/** Store the error of commit or rollback */
			private function end_transaction(bool $return): bool {
				$this->transaction = false; // a failed commit rolls the transaction back
				if (!$return) {
					$error = oci_error($this->link);
					$this->errno = $error["code"];
					$this->error = $error["message"];
				}
				return $return;
			}
		}

		class Result {
			public $num_rows;
			private $result, $offset = 1;

			function __construct($result) {
				$this->result = $result;
			}

			private function convert($row) {
				foreach ((array) $row as $key => $val) {
					if (is_a($val, 'OCILob') || is_a($val, 'OCI-Lob')) {
						$row[$key] = $val->load();
					}
				}
				return $row;
			}

			function fetch_assoc() {
				return $this->convert(oci_fetch_assoc($this->result));
			}

			function fetch_row() {
				return $this->convert(oci_fetch_row($this->result));
			}

			function fetch_field(): \stdClass {
				$column = $this->offset++;
				$return = new \stdClass;
				$return->name = oci_field_name($this->result, $column);
				$type = oci_field_type($this->result, $column);
				$return->native_type = idx(array(100 => "binary_float", "binary_double"), $type, $type); // oci_field_type() returns the code instead of the name for these
				return $return;
			}
		}

	} elseif (extension_loaded("pdo_oci")) {
		class Db extends PdoDb {
			public $extension = "PDO_OCI";
			public $timeout = 0; // seconds, limits the next query only
			private $query_timeout = 0; // milliseconds set by timeout(), limits all queries

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				return $this->dsn("oci:dbname=//" . easy_connect($server) . ";charset=AL32UTF8", $username, $password);
			}

			function select_db(string $database) {
				return $this->query("ALTER SESSION SET CURRENT_SCHEMA = " . idf_escape($database));
			}

			function query(string $query, bool $unbuffered = false) {
				$timeout = $this->timeout;
				if (!$timeout) {
					return parent::query($query, $unbuffered);
				}
				$query_timeout = $this->query_timeout; // timeout() overwrites it
				$this->timeout = 0;
				$this->timeout(1000 * $timeout);
				$return = parent::query($query, $unbuffered);
				$this->timeout($query_timeout);
				return $return;
			}

			function timeout(int $ms): bool {
				$this->query_timeout = $ms;
				return $this->pdo->setAttribute(1004, $ms); // 1004 - PDO::OCI_ATTR_CALL_TIMEOUT available since PHP 8.0
			}
		}

	}



	class Driver extends SqlDriver {
		static $extensions = array("OCI8", "PDO_OCI");
		static $jush = "oracle";

		static $serverPath = true; // the service name in the Easy Connect syntax

		public $insertFunctions = array( //! no parentheses
			"date" => "current_date",
			"timestamp" => "current_timestamp",
		);
		public $editFunctions = array(
			"number|float|double" => "+/-",
			"date|timestamp" => "+ interval/- interval",
			"char|clob" => "||",
		);

		public $functions = array("length", "lower", "round", "upper");
		public $grouping = array("avg", "count", "count distinct", "max", "min", "sum");

		function operators(?array $tableStatus): array {
			return array("=", "<", ">", "<=", ">=", "!=", "LIKE", "LIKE %%", "IN", "BETWEEN", "IS NULL", "NOT LIKE", "NOT IN", "IS NOT NULL", "SQL");
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			$connection = parent::connect($server, $username, $password);
			if (is_object($connection)) {
				$connection->query("ALTER SESSION SET CURSOR_SHARING = FORCE" // convert the literals to binds so that a dictionary query compiled for one table is reused for the others
					. " NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'" // the ISO date and time formats sent by the edit form and import
					. " NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF'"
					. " NLS_TIMESTAMP_TZ_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF TZH:TZM'");
			}
			return $connection;
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			$this->types = array(
				lang(36) => array("number" => 38, "binary_float" => 12, "binary_double" => 21),
				lang(37) => array("date" => 19, "timestamp" => 29, "interval year" => 12, "interval day" => 28), //! year(), day() to second()
				lang(38) => array("char" => 2000, "varchar2" => 4000, "nchar" => 2000, "nvarchar2" => 4000, "clob" => 4294967295, "nclob" => 4294967295),
				lang(39) => array("raw" => 2000, "long raw" => 2147483648, "blob" => 4294967295, "bfile" => 4294967296),
				lang(41) => array("sdo_geometry" => 0),
			);
		}

		//! support empty $set in insert()

		function begin() {
			return $this->conn->begin(); // there is no command starting a transaction to print
		}

		function slowQuery(string $query, int $timeout) {
			$this->conn->timeout = $timeout;
			return $query;
		}

		function convertSearch(string $idf, array $val, array $field): string {
			$type = $field["type"];
			$pattern = strpos($val["op"], "LIKE") !== false;
			if ($type == "xmltype") {
				return "XMLSERIALIZE(CONTENT $idf AS VARCHAR2(4000))";
			}
			if ($type == "json") {
				return "JSON_SERIALIZE($idf)"; // TO_CHAR() doesn't accept JSON
			}
			if (preg_match('~^(date|timestamp)~', $type)) {
				return "TO_CHAR($idf, 'YYYY-MM-DD HH24:MI:SS')"; // the session format is not the searched one
			}
			if (preg_match('~char~', $type) || (preg_match('~clob~', $type) && $pattern)) {
				return $idf; // LIKE works on a LOB, the comparison operators don't
			}
			return (!$pattern && preg_match(number_type(), $type) ? $idf : "TO_CHAR($idf)");
		}

		function quoteBinary(string $s): string {
			return "HEXTORAW(" . q(bin2hex($s)) . ")"; //! the literal is limited to 4000 characters
		}

		function typeName(\stdClass $field): string {
			return strtolower(parent::typeName($field)); // OCI8 and PDO_OCI report the type names in upper case
		}

		function hasCStyleEscapes(): bool {
			return true;
		}

		function errorLine(string $query): int {
			$offset = (isset($this->conn->error_offset) ? $this->conn->error_offset : 0); // only OCI8 reports it
			return ($offset ? substr_count($query, "\n", 0, min($offset, strlen($query))) + 1 : 0);
		}

		function tableHelp(string $name, bool $is_view = false) {
			if (DB == "SYS") {
				// V$SESSION is a public synonym of SYS.V_$SESSION, GV$ views are documented together with V$
				if (preg_match('~^G?V_\$(.+)~', $name, $match)) {
					return "refrn/V-$match[1].html";
				}
				if (preg_match('~^(ALL|DBA|USER)_~', $name)) {
					return "refrn/$name.html";
				}
			}
		}

		function select(string $table, array $select, array $where, array $group, array $order = array(), int $limit = 1, ?int $page = 0, bool $print = false) {
			// fetching a row with a raw object column fails (ORA-00932) so unlike in MySQL, the conversions appended next to * don't help - * must be expanded to convert the objects in SQL
			if (in_array("*", $select)) {
				$convert = array();
				$found = false;
				foreach (fields($table) as $name => $field) {
					$as = convert_field($field);
					$found = ($found || $as);
					$convert[] = ($as ? "$as AS " : "") . idf_escape($name);
				}
				if ($found) {
					$select = $convert; // also drops the appended conversions, their aliases would collide in the subquery added by limit()
				}
			}
			return parent::select($table, $select, $where, $group, $order, $limit, $page, $print);
		}

		function allFields(): array {
			$return = array();
			// no filter to tables and views - it only excludes rare clusters and slows the query down threefold
			$rows = get_rows('SELECT c.table_name "tab", c.column_name "field", c.data_type "type", c.nullable "nullable",
	c.data_precision "precision", c.data_scale "scale", c.char_col_decl_length "char_length"
FROM all_tab_columns c
WHERE ' . where_owner("c.owner") . '
ORDER BY c.table_name, c.column_id', $this->conn);
			foreach ($rows as $row) {
				$length = ($row["precision"] == "" && $row["scale"] != "" ? "*" : $row["precision"]) . ",$row[scale]"; // INTEGER is NUMBER(*,0)
				$row["length"] = (strpos($row["type"], "(") ? "" : ($length == "," ? $row["char_length"] : $length));
				$row["type"] = strtolower($row["type"]);
				$row["null"] = ($row["nullable"] == "Y");
				$return[$row["tab"]][] = $row;
			}
			return $return;
		}
	}



	function idf_escape(string $idf): string {
		return '"' . str_replace('"', '""', $idf) . '"';
	}

	function table(string $idf): string {
		return idf_escape($idf);
	}

	function get_databases(bool $flush): array {
		// oracle_maintained skips the internal schemas, the column is available since Oracle 12.1
		$return = get_vals("SELECT username FROM all_users WHERE oracle_maintained = 'N' ORDER BY 1");
		return ($return ?: get_vals("SELECT username FROM all_users ORDER BY 1"));
	}

	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return ($offset ? " * FROM (SELECT t.*, rownum AS rnum FROM (SELECT $query$where) t WHERE rownum <= " . ($limit + $offset) . ") WHERE rnum > $offset"
			: ($limit ? " * FROM (SELECT $query$where) WHERE rownum <= " . ($limit + $offset)
			: " $query$where"
		));
	}

	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return " $query$where"; //! limit
	}

	function db_collation(string $db, array $collations): string {
		static $return; // the character set is common to all schemas, the database list asks for each one
		if ($return === null) {
			$return = get_val("SELECT value FROM nls_database_parameters WHERE parameter = 'NLS_CHARACTERSET'");
		}
		return $return;
	}

	function logged_user(): string {
		return get_val("SELECT USER FROM DUAL");
	}

	function where_owner(string $owner = "owner"): string {
		return "$owner = " . q(DB); // an empty DB matches no object
	}

	function views_table(string $columns): string {
		return "(SELECT $columns FROM all_views WHERE " . where_owner() . ")";
	}

	// all_objects is much faster than all_tables, which digs into segments and statistics (hundreds of ms on an idle XE)
	// a materialized view has a container table of the same name so including 'TABLE' and 'VIEW' matches all_tables UNION all_views
	function objects_table(): string {
		return "(SELECT object_name, DECODE(object_type, 'VIEW', 'view', 'table') object_type FROM all_objects WHERE " . where_owner() . " AND object_type IN ('TABLE', 'VIEW'))";
	}

	function tables_list(): array {
		return get_key_vals("SELECT * FROM " . objects_table() . " ORDER BY 1");
	}

	function count_tables(array $databases): array {
		$return = array();
		foreach ($databases as $db) {
			$return[$db] = get_val("SELECT COUNT(*) FROM all_objects WHERE object_type IN ('TABLE', 'VIEW') AND owner = " . q($db));
		}
		return $return;
	}

	function table_status(string $name = "", bool $fast = false): array {
		$return = array();
		$search = q($name);
		if ($fast || $name != "") {
			// sizes and rows are displayed only in the list of all tables; compiling the user_segments query costs ~750 ms after an instance restart
			foreach (get_rows('SELECT object_name "Name", object_type "Engine" FROM ' . objects_table() . ($name != "" ? " WHERE object_name = $search" : "") . ' ORDER BY 1') as $row) {
				$return[$row["Name"]] = $row;
			}
			return $return;
		}
		foreach (
			// sizes are available only for segments of the current user
			get_rows('SELECT t.table_name "Name", \'table\' "Engine", s.bytes "Data_length", i.bytes "Index_length", t.num_rows "Rows"
FROM all_tables t
LEFT JOIN (SELECT segment_name, SUM(bytes) bytes FROM user_segments WHERE segment_type LIKE \'TABLE%\' GROUP BY segment_name) s ON s.segment_name = t.table_name
LEFT JOIN (SELECT i.table_name, SUM(s.bytes) bytes FROM user_indexes i
	JOIN user_segments s ON s.segment_name = i.index_name AND s.segment_type LIKE \'INDEX%\' GROUP BY i.table_name) i ON i.table_name = t.table_name
WHERE ' . where_owner("t.owner") . "
UNION SELECT view_name, 'view', 0, 0, 0 FROM " . views_table("view_name") . "
ORDER BY 1") as $row
		) {
			$return[$row["Name"]] = $row;
		}
		// a partitioned index has status N/A, its partitions have their own
		foreach (
			get_vals("SELECT table_name FROM all_indexes ai WHERE " . where_owner("table_owner") . " AND (status = 'UNUSABLE'
	OR EXISTS (SELECT 1 FROM all_ind_partitions aip WHERE aip.index_owner = ai.owner AND aip.index_name = ai.index_name AND aip.status = 'UNUSABLE')
	OR EXISTS (SELECT 1 FROM all_ind_subpartitions ais WHERE ais.index_owner = ai.owner AND ais.index_name = ai.index_name AND ais.status = 'UNUSABLE'))") as $table
		) {
			if ($return[$table]) { // don't create an entry for an object not listed above
				$return[$table]["invalid_index"] = "1";
			}
		}
		return $return;
	}

	function is_view(array $table_status): bool {
		return $table_status["Engine"] == "view";
	}

	function fk_support(array $table_status): bool {
		return true;
	}

	function fields(string $table): array {
		$return = array();
		$identity = null;
		$primary = array();
		foreach (table_constraints($table) as $constraint) {
			if ($constraint["type"] == "P") {
				$primary = $constraint["columns"];
			}
		}
		foreach (get_rows("SELECT * FROM all_tab_columns WHERE table_name = " . q($table) . " AND " . where_owner() . " ORDER BY column_id") as $row) {
			$type = $row["DATA_TYPE"];
			$length = ($row["DATA_PRECISION"] == "" && $row["DATA_SCALE"] != "" ? "*" : $row["DATA_PRECISION"]) . ",$row[DATA_SCALE]"; // INTEGER is NUMBER(*,0)
			if ($length == ",") {
				$length = ($type == "RAW" ? $row["DATA_LENGTH"] : (preg_match('~CHAR~', $type) ? $row["CHAR_COL_DECL_LENGTH"] : "")); // CLOB reports 4000
				if ($row["CHAR_USED"] == "C" && preg_match('~^(VARCHAR2|CHAR)$~', $type)) {
					$length = "$row[CHAR_LENGTH] CHAR"; // the declared length is in bytes, NVARCHAR2 and NCHAR are always in characters
				}
			} elseif (strpos($type, "(")) {
				$length = ""; // the type includes the precision, e.g. TIMESTAMP(6) WITH TIME ZONE
			}
			$default = $row["DATA_DEFAULT"];
			$default_sql = false;
			if ($default !== null) {
				$default = rtrim($default); // Oracle pads the default by a space
				if (preg_match("~^'(?:[^']|'')*'\$~s", $default)) {
					$default = idf_unescape($default); // a string is stored as a quoted literal
				} elseif (preg_match('~^NULL$~i', $default)) {
					$default = null;
				} else {
					$default_sql = !is_numeric($default);
				}
			}
			if ($row["IDENTITY_COLUMN"] == "YES") {
				if ($identity === null) { // all_tab_identity_cols exists only since Oracle 12c, which introduced identity columns
					$identity = get_key_vals("SELECT column_name, generation_type FROM all_tab_identity_cols WHERE table_name = " . q($table) . " AND " . where_owner());
				}
				$default = "GENERATED " . $identity[$row["COLUMN_NAME"]] . ($row["DEFAULT_ON_NULL"] == "YES" ? " ON NULL" : "") . " AS IDENTITY"; // instead of the internal sequence
			}
			$privileges = array("insert" => 1, "select" => 1, "update" => 1, "order" => 1);
			if ($row["DATA_TYPE_OWNER"] == "" || $type == "XMLTYPE") { // an object type, e.g. SDO_GEOMETRY, can't be compared with a string
				$privileges["where"] = 1;
			}
			$return[$row["COLUMN_NAME"]] = array(
				"field" => $row["COLUMN_NAME"],
				"full_type" => $type . ($length ? "($length)" : ""),
				"type" => strtolower($type),
				"length" => $length,
				"default" => $default,
				"default_sql" => ($default_sql && $row["IDENTITY_COLUMN"] != "YES"),
				"null" => ($row["NULLABLE"] == "Y"),
				"auto_increment" => ($row["IDENTITY_COLUMN"] == "YES"),
				//! "collation" => $row["CHARACTER_SET_NAME"],
				"privileges" => $privileges,
				//! "comment" => $row["Comment"],
				"primary" => in_array($row["COLUMN_NAME"], $primary),
			);
		}
		return $return;
	}

	/** Get the primary, unique and referential constraints of the table with their columns in position order
	* @return array<string, array{type: string, columns: list<string>, r_owner: string, r_constraint: string, delete_rule: string}>
	*/
	function table_constraints(string $table, ?Db $connection2 = null): array {
		// one statement shape for both indexes() and foreign_keys() - every statement over all_constraints takes ~0.5 s to compile after a restart of the server
		static $cache = array(); // pages call both indexes() and foreign_keys()
		if (!$connection2 && isset($cache[$table])) {
			return $cache[$table];
		}
		$return = array();
		foreach (
			get_rows('SELECT c.constraint_name "name", c.constraint_type "type", c.r_owner "r_owner", c.r_constraint_name "r_constraint", c.delete_rule "delete_rule", cc.column_name "column"
FROM all_constraints c
JOIN all_cons_columns cc ON cc.owner = c.owner AND cc.constraint_name = c.constraint_name
WHERE c.constraint_type IN (\'P\', \'U\', \'R\') AND ' . where_owner("c.owner") . " AND c.table_name = " . q($table) . '
ORDER BY cc.position', $connection2) as $row
		) {
			$name = $row["name"];
			$return[$name]["type"] = $row["type"];
			$return[$name]["r_owner"] = $row["r_owner"];
			$return[$name]["r_constraint"] = $row["r_constraint"];
			$return[$name]["delete_rule"] = $row["delete_rule"];
			$return[$name]["columns"][] = $row["column"];
		}
		if (!$connection2) {
			$cache[$table] = $return;
		}
		return $return;
	}

	function indexes(string $table, ?Db $connection2 = null): array {
		$return = array();
		$constraints = array();
		$partitioned = array();
		foreach (table_constraints($table, $connection2) as $name => $constraint) {
			$constraints[$name] = $constraint["type"];
		}
		foreach (
			get_rows("SELECT aic.*, atc.data_default, ai.status, ai.partitioned
FROM all_ind_columns aic
JOIN all_indexes ai ON ai.owner = aic.index_owner AND ai.index_name = aic.index_name
LEFT JOIN all_tab_cols atc ON aic.column_name = atc.column_name AND aic.table_name = atc.table_name AND aic.index_owner = atc.owner
WHERE aic.table_name = " . q($table) . " AND " . where_owner("aic.table_owner") . "
ORDER BY aic.column_position", $connection2) as $row
		) {
			$index_name = $row["INDEX_NAME"];
			$column_name = $row["DATA_DEFAULT"];
			$column_name = ($column_name ? trim($column_name, '"') : $row["COLUMN_NAME"]); // trim - possibly wrapped in quotes but never contains quotes inside
			$type = idx($constraints, $index_name);
			$return[$index_name]["type"] = ($type == "P" ? "PRIMARY" : ($type == "U" ? "UNIQUE" : "INDEX"));
			$return[$index_name]["invalid"] = ($row["STATUS"] == "UNUSABLE");
			$return[$index_name]["columns"][] = $column_name;
			$return[$index_name]["lengths"][] = ($row["CHAR_LENGTH"] && $row["CHAR_LENGTH"] != $row["COLUMN_LENGTH"] ? $row["CHAR_LENGTH"] : null);
			$return[$index_name]["descs"][] = ($row["DESCEND"] && $row["DESCEND"] == "DESC" ? '1' : null);
			if ($row["PARTITIONED"] == "YES") {
				$partitioned[$index_name] = q($index_name);
			}
		}
		if ($partitioned) {
			// a partitioned index has status N/A, its partitions have their own; EXISTS over them in the query above took ~0.3 s each to compile
			$in = where_owner("index_owner") . " AND index_name IN (" . implode(", ", $partitioned) . ") AND status = 'UNUSABLE'";
			foreach (get_rows("SELECT index_name FROM all_ind_partitions WHERE $in UNION SELECT index_name FROM all_ind_subpartitions WHERE $in", $connection2) as $row) {
				$return[$row["INDEX_NAME"]]["invalid"] = true;
			}
		}
		uasort($return, function ($a, $b) {
			// the constraint indexes first as the removed ORDER BY ac.constraint_type did, the callers pick the first usable index
			$order = array("PRIMARY" => 0, "UNIQUE" => 1, "INDEX" => 2);
			return $order[$a["type"]] - $order[$b["type"]];
		});
		return $return;
	}

	function view(string $name): array {
		$rows = get_rows('SELECT text "select" FROM ' . views_table("view_name, text") . ' WHERE view_name = ' . q($name));
		return ($rows ? $rows[0] : array());
	}

	function collations(): array {
		return array(); //!
	}

	function information_schema(string $db, string $schema = ""): bool {
		return in_array($schema != "" ? $schema : $db, array("INFORMATION_SCHEMA", "SYS", "SYSTEM"));
	}

	function error(): string {
		return h(connection()->error); //! highlight sqltext from offset
	}

	function explain(Db $connection, string $query) {
		$connection->query("EXPLAIN PLAN FOR $query");
		return $connection->query("SELECT * FROM plan_table");
	}

	function found_rows(array $table_status, array $where) {
	}

	function auto_increment(): string {
		return "";
	}

	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$alter = $drop = array();
		$orig_fields = ($table ? fields($table) : array());
		foreach ($fields as $field) {
			$val = $field[1];
			if ($val && $field[0] != "" && idf_escape($field[0]) != $val[0]) {
				queries("ALTER TABLE " . table($table) . " RENAME COLUMN " . idf_escape($field[0]) . " TO $val[0]");
			}
			$orig_field = $orig_fields[$field[0]];
			if ($val && $orig_field) {
				$old = process_field($orig_field, $orig_field);
				if (array_slice($val, 1) == array_slice($old, 1)) {
					continue; // only renamed above, MODIFY of the same type fails e.g. in CLOB
				}
				if ($val[2] == $old[2]) {
					$val[2] = "";
				}
			}
			if ($val) {
				list($val[2], $val[3]) = array($val[3], $val[2]); // Oracle expects DEFAULT before NOT NULL
				$alter[] = ($table != "" ? ($field[0] != "" ? "MODIFY (" : "ADD (") : "  ") . implode($val) . ($table != "" ? ")" : "");
			} else {
				$drop[] = idf_escape($field[0]);
			}
		}
		$alter = array_merge($alter, $foreign);
		if ($table == "") {
			return queries("CREATE TABLE " . table($name) . " (\n" . implode(",\n", $alter) . "\n)");
		}
		return (!$alter || queries("ALTER TABLE " . table($table) . "\n" . implode("\n", $alter)))
			&& (!$drop || queries("ALTER TABLE " . table($table) . " DROP (" . implode(", ", $drop) . ")"))
			&& ($table == $name || queries("ALTER TABLE " . table($table) . " RENAME TO " . table($name)))
		;
	}

	function alter_indexes(string $table, $alter) {
		$drop = array();
		$queries = array();
		foreach ($alter as $val) {
			if ($val[0] != "INDEX") {
				$val[2] = preg_replace('~ DESC$~', '', $val[2]);
				$create = ($val[2] == "DROP"
					? "\nDROP CONSTRAINT " . idf_escape($val[1])
					: "\nADD" . ($val[1] != "" ? " CONSTRAINT " . idf_escape($val[1]) : "") . " $val[0] " . ($val[0] == "PRIMARY" ? "KEY " : "") . "(" . implode(", ", $val[2]) . ")"
				);
				array_unshift($queries, "ALTER TABLE " . table($table) . $create);
			} elseif ($val[2] == "DROP") {
				$drop[] = idf_escape($val[1]);
			} else {
				$queries[] = "CREATE INDEX " . idf_escape($val[1] != "" ? $val[1] : uniqid($table . "_")) . " ON " . table($table) . " (" . implode(", ", $val[2]) . ")";
			}
		}
		if ($drop) {
			array_unshift($queries, "DROP INDEX " . implode(", ", $drop));
		}
		foreach ($queries as $query) {
			if (!queries($query)) {
				return false;
			}
		}
		return true;
	}

	function foreign_keys(string $table): array {
		$return = array();
		$targets = array();
		foreach (table_constraints($table) as $name => $constraint) {
			if ($constraint["type"] == "R") {
				$return[$name] = array(
					"source" => $constraint["columns"],
					"target" => array(),
					"on_delete" => $constraint["delete_rule"],
					"on_update" => null,
				);
				$targets[$name] = array($constraint["r_owner"], $constraint["r_constraint"]);
			}
		}
		if ($targets) {
			$where = array();
			foreach ($targets as $target) {
				$where[] = "(owner = " . q($target[0]) . " AND constraint_name = " . q($target[1]) . ")";
			}
			foreach (get_rows("SELECT owner, constraint_name, table_name, column_name FROM all_cons_columns WHERE " . implode(" OR ", array_unique($where)) . " ORDER BY position") as $row) {
				foreach ($targets as $name => $target) {
					if ($target == array($row["OWNER"], $row["CONSTRAINT_NAME"])) {
						$return[$name]["db"] = ($row["OWNER"] == DB ? "" : $row["OWNER"]); // the other drivers leave the current database empty
						$return[$name]["table"] = $row["TABLE_NAME"];
						$return[$name]["target"][] = $row["COLUMN_NAME"];
					}
				}
			}
		}
		return $return;
	}

	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array();
		}
		$rows = get_rows('SELECT trigger_name "Trigger", trigger_type "Type", triggering_event "Event", trigger_body "Statement"
FROM all_triggers
WHERE trigger_name = ' . q($name) . " AND " . where_owner());
		$return = reset($rows);
		if ($return) {
			$type = $return["Type"]; // e.g. 'BEFORE STATEMENT', 'AFTER EACH ROW', 'INSTEAD OF', 'COMPOUND'
			$return["Timing"] = (preg_match('~^(BEFORE|AFTER|INSTEAD OF)~', $type, $match) ? $match[1] : $type);
			$return["Type"] = (preg_match('~EACH ROW~', $type) || $type == "INSTEAD OF" ? "FOR EACH ROW" : "");
		}
		return ($return ?: array());
	}

	function triggers(string $table): array {
		$return = array();
		foreach (get_rows("SELECT trigger_name, trigger_type, triggering_event FROM all_triggers WHERE table_name = " . q($table) . " AND " . where_owner()) as $row) {
			$return[$row["TRIGGER_NAME"]] = array(preg_replace('~ (STATEMENT|EACH ROW)$~', '', $row["TRIGGER_TYPE"]), $row["TRIGGERING_EVENT"]);
		}
		return $return;
	}

	function trigger_options(): array {
		return array(
			"Timing" => array("BEFORE", "AFTER", "INSTEAD OF"),
			"Event" => array("INSERT", "UPDATE", "DELETE", "INSERT OR UPDATE", "INSERT OR DELETE", "UPDATE OR DELETE", "INSERT OR UPDATE OR DELETE"), //! UPDATE OF columns
			"Type" => array("FOR EACH ROW", ""), // a statement level trigger has no clause
		);
	}

	function truncate_tables(array $tables): bool {
		return apply_queries("TRUNCATE TABLE", $tables);
	}

	function drop_views(array $views) {
		return apply_queries("DROP VIEW", $views);
	}

	function drop_tables(array $tables) {
		return apply_queries("DROP TABLE", $tables);
	}

	function last_id($result): string {
		return "0"; //!
	}

	function create_database(string $db, string $collation) {
		// a schema-only account, available since Oracle 18c; the quota is charged to the owner so the new schema needs it
		$return = queries("CREATE USER " . idf_escape($db) . " NO AUTHENTICATION");
		return ($return ? queries("GRANT UNLIMITED TABLESPACE TO " . idf_escape($db)) : $return);
	}

	function drop_databases(array $databases): bool {
		$return = true;
		foreach ($databases as $db) {
			$return = !!queries("DROP USER " . idf_escape($db) . " CASCADE") && $return;
		}
		return $return;
	}

	function rename_database(string $name, string $collation): bool {
		return !!queries("ALTER USER " . idf_escape(DB) . " RENAME TO " . idf_escape($name)); // Oracle reports ORA-03001: unimplemented feature
	}

	function show_variables(): array {
		return get_rows('SELECT name, display_value FROM v$parameter');
	}

	function show_status(): array {
		$return = array();
		$rows = get_rows('SELECT * FROM v$instance');
		foreach (reset($rows) as $key => $val) {
			$return[] = array($key, $val);
		}
		return $return;
	}

	function process_list(): array {
		return get_rows('SELECT
	sess.process AS "process",
	sess.username AS "user",
	sess.schemaname AS "schema",
	sess.status AS "status",
	sess.wait_class AS "wait_class",
	sess.seconds_in_wait AS "seconds_in_wait",
	sql.sql_text AS "sql_text",
	sess.machine AS "machine",
	sess.port AS "port"
FROM v$session sess
LEFT JOIN v$sql sql ON sql.sql_id = sess.sql_id
WHERE sess.type = \'USER\'
ORDER BY PROCESS
');
	}

	function convert_field(array $field) {
		if ($field["type"] == "sdo_geometry") {
			return "SDO_UTIL.TO_WKTGEOMETRY(" . idf_escape($field["field"]) . ")";
		}
	}

	function unconvert_field(array $field, string $return): string {
		return ($field["type"] == "sdo_geometry" ? "SDO_UTIL.FROM_WKTGEOMETRY($return)" : $return);
	}

	function support(string $feature): bool {
		return preg_match('~^(columns|database|drop_col|fast_status|indexes|descidx|processlist|sql|status|table|trigger|variables|view|view_trigger)$~', $feature);
	}
}

?>
<?php
// any method change in this file should be transferred to editor/include/adminer.inc.php

/** Default Adminer plugin; it should call methods via adminer()->f() instead of $this->f() to give chance to other plugins */
class Adminer {
	/** @var Adminer|Plugins|null */ static $instance;
	/** @visibility protected(set) */ public string $error = ''; // HTML

	/** Name in title and navigation
	* @return string HTML code
	*/
	function name(): string {
		return "<a href='https://www.adminer.org/'" . target_blank() . " id='h1'><img src='" . h(preg_replace("~\\?.*~", "", ME) . "?file=logo.svg&version=6.3.3+dc69754c") . "' width='24' height='24' alt='' id='logo'>Adminer</a>";
	}

	/** Connection parameters
	* @return array{string, string, string}
	*/
	function credentials(): array {
		return array(SERVER, $_GET["username"], get_password());
	}

	/** Get SSL connection options
	* @return string[]|void
	*/
	function connectSsl() {
	}

	/** Get key used for permanent login
	* @return string cryptic string which gets combined with password or '' in case of an error
	*/
	function permanentLogin(bool $create = false): string {
		return password_file($create);
	}

	/** Return key used to group brute force attacks; behind a reverse proxy, you want to return the last part of X-Forwarded-For */
	function bruteForceKey(): string {
		return $_SERVER["REMOTE_ADDR"];
	}

	/** Decide whether to require the CSRF token when logging in, a form on another website doesn't have it */
	function verifyLoginToken(): bool {
		return true;
	}

	/** Get server name displayed in breadcrumbs
	* @return string HTML code or null
	*/
	function serverName(?string $server): string {
		return h($server);
	}

	/** Identifier of selected database */
	function database(): ?string {
		// should be used everywhere instead of DB
		return DB;
	}

	/** Get list of databases
	* @return list<string>
	*/
	function databases(bool $flush = true): array {
		return get_databases($flush);
	}

	/** Print links after list of plugins */
	function pluginsLinks(): void {
	}

	/** Operators used in select
	* @param ?TableStatus $tableStatus null in the search through all tables
	* @return list<string> operators
	*/
	function operators(?array $tableStatus = null): array {
		return driver()->operators($tableStatus);
	}

	/** Get list of schemas
	* @return list<string>
	*/
	function schemas(): array {
		$return = schemas();
		if ($_GET["ns"] != "" && !in_array($_GET["ns"], $return)) {
			array_unshift($return, $_GET["ns"]);
		}
		return $return;
	}

	/** Specify limit for waiting on some slow queries like DB list
	* @return float number of seconds
	*/
	function queryTimeout(): float {
		return 2;
	}

	/** Called after connecting and selecting a database */
	function afterConnect(): void {
	}

	/** Headers to send before HTML output */
	function headers(): void {
	}

	/** Get Content Security Policy headers
	* @param list<string[]> $csp of arrays with directive name in key, allowed sources in value
	* @return list<string[]> same as $csp
	*/
	function csp(array $csp): array {
		return $csp;
	}

	/** Decide whether to check for a new Adminer version */
	function verifyVersion(): bool {
		return true;
	}

	/** Get HTML code of the donation link in the top right corner, empty string to hide it */
	function donation(): string {
		return "<a href='https://www.adminer.org/donation/'" . target_blank() . " id='donation' title='" . lang(45) . "'>❤️</a>";
	}

	/** Print the script maintaining the service worker */
	function serviceWorker(): void {
		service_worker();
	}

	/** Get the web app manifest allowing to install Adminer as an application, empty array to not offer it
	* @return mixed[]
	*/
	function manifest(): array {
		$host = $_SERVER["HTTP_HOST"] ?: $_SERVER["SERVER_NAME"]; // HTTP_HOST is not sent by HTTP/1.0 clients
		// relative to the manifest served by Adminer itself; ME holds no filename if Adminer is the directory index
		$self = preg_replace('~\?.*~', '', ME) ?: '.';
		return array(
			'name' => "Adminer" . ($host != "" ? " - $host" : ""), // the host distinguishes the applications installed from several servers
			'short_name' => 'Adminer',
			'description' => lang(46),
			'start_url' => $self,
			'scope' => $self, // the same as the scope of the service worker; the default would be the whole directory
			'display' => 'minimal-ui', // to keep the Back button which Adminer relies on
			'icons' => array(array('src' => preg_replace("~\\?.*~", "", ME) . "?file=logo.svg&version=6.3.3+dc69754c", 'sizes' => 'any', 'type' => 'image/svg+xml')), // https://crbug.com/40925759
		);
	}

	/** Print HTML code inside <head>
	* @param bool $dark dark CSS: false to disable, true to force, null to base on user preferences
	* @return bool true to link favicon.ico
	*/
	function head(?bool $dark = null): bool {
		return true;
	}

	/** Print extra classes in <body class>; must start with a space */
	function bodyClass(): void {
		echo " adminer";
	}

	/** Get URLs of the CSS files
	* @return string[] key is URL, value is either 'light' (supports only light color scheme), 'dark' or '' (both)
	*/
	function css(): array {
		$return = array();
		foreach (array("", "-dark") as $mode) {
			$filename = "adminer$mode.css";
			if (file_exists($filename)) {
				$file = file_get_contents($filename);
				$return["$filename?v=" . crc32($file)] = ($mode
					? "dark"
					: (preg_match('~prefers-color-scheme:\s*dark~', $file) ? '' : 'light')
				);
			}
		}
		return $return;
	}

	/** Print login form */
	function loginForm(): void {
		echo "<table class='layout'>\n";
		// this is matched by compile.php
		echo adminer()->loginFormField(
			'driver',
			'<tr><th id="label-driver">' . lang(47) . '<td>',
			html_select("auth[driver]", SqlDriver::$drivers, DRIVER, on('change', 'loginDriver'), 'label-driver')
		);
		echo adminer()->loginFormField(
			'server',
			'<tr><th id="label-server">' . lang(48) . '<td>',
			"<input name='auth[server]' aria-labelledby='label-server' value='" . h(SERVER) . "' title='" . lang(49) . "' placeholder='localhost' autocapitalize='off'>"
		);
		// this is matched by compile.php
		echo adminer()->loginFormField(
			'username',
			'<tr><th id="label-username">' . lang(50) . '<td>',
			'<input name="auth[username]" id="username" aria-labelledby="label-username" autofocus value="' . h($_GET["username"]) . '" autocomplete="username" autocapitalize="off">'
				. script("fire(qs('#username').form['auth[driver]'], 'change');")
		);
		echo adminer()->loginFormField(
			'password',
			'<tr><th id="label-password">' . lang(51) . '<td>',
			'<input type="password" name="auth[password]" aria-labelledby="label-password" autocomplete="current-password">'
		);
		echo adminer()->loginFormField(
			'db',
			'<tr><th id="label-db">' . lang(17) . '<td>',
			'<input name="auth[db]" aria-labelledby="label-db" value="' . h($_GET["db"]) . '" autocapitalize="off">'
		);
		echo "</table>\n";
		echo "<p><input type='submit' value='" . lang(52) . "'>\n";
		echo checkbox("auth[permanent]", 1, $_COOKIE["adminer_permanent"], lang(53)) . "\n";
	}

	/** Get login form field
	* @param string $heading HTML
	* @param string $value HTML
	*/
	function loginFormField(string $name, string $heading, string $value): string {
		return $heading . $value . "\n";
	}

	/** Authorize the user
	* @return mixed true for success, string for error message, false for unknown error
	*/
	function login(string $login, #[\SensitiveParameter] string $password) {
		if ($password == "") {
			return lang(54) . require_password_link(null);
		}
		if (!Driver::$passwords) {
			return lang(55) . require_password_link($password);
		}
		if (!password_required()) {
			return lang(56) . require_password_link($password);
		}
		return true;
	}

	/** Table caption used in navigation and headings
	* @param TableStatus $tableStatus
	* @return string HTML code, "" to ignore table
	*/
	function tableName(array $tableStatus): string {
		return h($tableStatus["Name"]);
	}

	/** Field caption used in select and edit
	* @param Field|RoutineField $field
	* @param int $order order of column in select
	* @return string HTML code, "" to ignore field
	*/
	function fieldName(array $field, int $order = 0): string {
		$type = $field["full_type"] . ($field["null"] ? " NULL" : "");
		$comment = $field["comment"];
		return '<span title="' . h($type . ($comment != "" ? ($type ? ": " : "") . $comment : '')) . '">' . h($field["field"]) . '</span>';
	}

	/** Get comment of a schema, table, column or routine
	* @param 'SCHEMA'|'TABLE'|'COLUMN'|'PROCEDURE'|'FUNCTION' $type
	* @param ?string $comment null if the driver doesn't return comments
	* @return string HTML code
	*/
	function commentValue(string $type, ?string $comment): string {
		if ($comment == "" || $type == 'SCHEMA' || $type == 'TABLE' || $type == 'COLUMN') {
			return h($comment);
		}
		// routine comments usually hold documentation, e.g. in the MySQL sys schema
		/** Format string as table row */
		$pre_tr = function (string $s, string $cell = 'td'): string {
			return preg_replace('~^~m', '<tr>', preg_replace('~\|~', "<$cell>", preg_replace('~\|$~m', "", rtrim($s))));
		};
		$table = '(\+--[-+]+\+\n)';
		$row = '(\| .* \|\n)';
		return "<pre>\n" . preg_replace_callback(
			"~^$table?$row$table?($row*)$table?~m",
			function ($match) use ($pre_tr) {
				return "<table>\n" . ($match[1] ? "<thead>" . $pre_tr($match[2], 'th') . "<tbody>\n" : $pre_tr($match[2])) . $pre_tr($match[4]) . "\n</table>";
			},
			preg_replace(
				'~(\n(    -|mysql)&gt; )(.+)~',
				"\\1<code class='jush-sql'>\\3</code>",
				preg_replace('~(.+)\n---+\n~', "<b>\\1</b>\n", h($comment))
			)
		) . "</pre>\n";
	}

	/** Get input for editing a comment
	* @param 'SCHEMA'|'TABLE'|'COLUMN' $type
	* @param string $attrs attributes to use inside the tag
	* @param ?string $comment null if the driver doesn't return comments
	* @return string HTML code
	*/
	function commentInput(string $type, string $attrs, ?string $comment): string {
		$value = h($comment);
		return (preg_match('~\n~', $value) // $value is never null unlike $comment
			? "<textarea$attrs rows='2' cols='" . ($type == 'TABLE' ? 20 : 30) . "' style='vertical-align: bottom;'>\n$value</textarea>" // \n to preserve the leading newline
			: "<input$attrs value='$value'>"
		);
	}

	/** Print links after select heading
	* @param TableStatus $tableStatus
	* @param ?string $set new item options, NULL for no new item
	*/
	function selectLinks(array $tableStatus, ?string $set = ""): void {
		$name = $tableStatus["Name"];
		echo '<p class="links">';
		$links = array();
		if ($name != "") {
			$links["select"] = lang(57);
		}
		if (support("table") || support("indexes")) {
			$links["table"] = lang(58);
		}
		if (support("table")) {
			if (is_view($tableStatus)) {
				if (support("view")) {
					$links["view"] = lang(59);
				}
			} elseif (function_exists('Adminer\alter_table') && $name != "") {
				$links["create"] = lang(60);
			}
		}
		if ($set !== null) {
			$links["edit"] = lang(61);
		}
		foreach ($links as $key => $val) {
			echo " <a href='" . h(ME) . "$key=" . url_escape($name) . ($key == "edit" ? $set : "") . "'" . bold(isset($_GET[$key])) . ">$val</a>";
		}
		echo "\n";
	}

	/** Get foreign keys for table
	* @return ForeignKey[] same format as foreign_keys()
	*/
	function foreignKeys(string $table): array {
		return foreign_keys($table);
	}

	/** Find backward keys for table
	* @return BackwardKey[]
	*/
	function backwardKeys(string $table, string $tableName): array {
		return array();
	}

	/** Print backward keys for row
	* @param BackwardKey[] $backwardKeys
	* @param string[] $row
	*/
	function backwardKeysPrint(array $backwardKeys, array $row): void {
	}

	/** Query printed in select before execution
	* @param string $query query to be executed
	* @param float $start start time of the query
	*/
	function selectQuery(string $query, float $start, bool $failed = false): string {
		$return = "\n";
		if (!$failed && ($warnings = driver()->warnings())) {
			$id = "warnings";
			$return = ", <a href='#$id' class='toggle'>" . lang(62) . "</a>"
				. "$return<div id='$id' class='hidden'>\n$warnings</div>\n"
			;
		}
		return "<p><code class='sql jush-" . JUSH . "'>" . h(str_replace("\n", " ", $query)) . "</code> <span class='time'>(" . format_time($start) . ")</span>"
			. (support("sql") ? " <a href='" . h(ME) . "sql=" . url_escape($query) . "' class='hover'>" . lang(20) . "</a>" : "")
			. $return
		;
	}

	/** Query printed in SQL command before execution
	* @param string $query query to be executed
	* @return string escaped query to be printed
	*/
	function sqlCommandQuery(string $query): string {
		return shorten_utf8(trim($query), 1000);
	}

	/** Print HTML code just before the Execute button in SQL command */
	function sqlPrintAfter(): void {
	}

	/** Get the maximum length of a URL with the query from SQL command, 0 to never put the query to the URL */
	function sqlUrlLength(): int {
		return 2000; // reasonable minimum is 2048
	}

	/** Get EXPLAIN of a SELECT in SQL command
	* @param string[] $orgtables table => orgtable from the result of $query
	* @return string HTML
	*/
	function explain(Db $connection, string $query, array $orgtables): string {
		$result = explain($connection, $query);
		if (!$result) {
			return "";
		}
		ob_start();
		print_select_result($result, $connection, $orgtables);
		return ob_get_clean();
	}

	/** Description of a row in a table
	* @return string SQL expression, empty string for no description
	*/
	function rowDescription(string $table): string {
		return "";
	}

	/** Get descriptions of selected data
	* @param list<array<?string>> $rows all data to print
	* @param list<ForeignKey>[] $foreignKeys
	* @return list<array<?string>>
	*/
	function rowDescriptions(array $rows, array $foreignKeys): array {
		return $rows;
	}

	/** Get a link to use in select table
	* @param string $val raw value of the field
	* @param array{type: string} $field
	* @return string|void null to create the default link
	*/
	function selectLink(?string $val, array $field) {
	}

	/** Value printed in select table
	* @param ?string $val HTML-escaped value to print
	* @param ?string $link link to foreign key
	* @param array{type: string, full_type?: string} $field
	* @param string $original original value before applying editVal() and escaping
	*/
	function selectVal(?string $val, ?string $link, array $field, ?string $original): string {
		$return = ($val === null ? "<i>NULL</i>"
			: (preg_match("~char|binary|boolean~", $field["type"]) && !preg_match("~var~", $field["type"]) ? "<code>$val</code>"
			: (preg_match('~^jsonb?$~', $field["full_type"]) ? "<code class='jush-json'>$val</code>"
			: $val)
		));
		if (is_blob($field) && !is_utf8($val)) {
			$return = "<i>" . lang(63, strlen($original)) . "</i>";
		}
		return ($link ? "<a href='" . h($link) . "'" . (is_url($link) ? target_blank() : "") . ">$return</a>" : $return);
	}

	/** Value conversion used in select and edit
	* @param array{type: string} $field
	*/
	function editVal(?string $val, array $field): ?string {
		return $val;
	}

	/** Get configuration options for AdminerConfig
	* @return string[] key is config description, value is HTML
	*/
	function config(): array {
		return array();
	}

	/** Print table structure in tabular format
	* @param Field[] $fields
	* @param TableStatus $tableStatus
	*/
	function tableStructurePrint(array $fields, ?array $tableStatus = null): void {
		echo "<div class='scrollable'>\n";
		echo "<table class='nowrap odds'>\n";
		echo "<thead><tr><th>" . lang(64) . "<th>" . lang(65) . (support("comment") ? "<th>" . lang(66) : "") . "<tbody>\n";
		$user_types = (support("type") ? types() : array()); // not structuredTypes() - the types created by extensions are offered in the type dropdown but the type page doesn't manage them
		foreach ($fields as $field) {
			echo "<tr><th>" . h($field["field"]) . doc_link(array(JUSH => $field["doc"]));
			$type = h($field["full_type"]);
			$collation = h($field["collation"]);
			echo "<td><span title='$collation'>"
				. (in_array($type, $user_types)
					? "<a href='" . h(ME . 'type=' . url_escape($type)) . "'>$type</a>"
					: $type . ($collation && isset($tableStatus["Collation"]) && $collation != $tableStatus["Collation"] ? " $collation" : ""))
				. "</span>"
			;
			echo ($field["null"] ? " <i>NULL</i>" : "");
			echo ($field["auto_increment"] ? " <i>" . lang(67) . "</i>" : "");
			echo (isset($field["default"])
				? " <span title='" . lang(68) . "'>[<b>" . ($field["generated"] || $field["default_sql"]
					? "<code class='sql jush-" . JUSH . "'>" . shorten_utf8(preg_replace('~\s+~', ' ', ltrim($field["default"])), 80, "</code>")
					: h($field["default"])
				) . "</b>]</span>"
				: ""
			);
			echo (support("comment") ? "<td>" . adminer()->commentValue('COLUMN', $field["comment"]) : "");
			echo "\n";
		}
		echo "</table>\n";
		echo "</div>\n";
	}

	/** Print list of indexes on table in tabular format
	* @param Index[] $indexes
	* @param TableStatus $tableStatus
	*/
	function tableIndexesPrint(array $indexes, array $tableStatus): void {
		$partial = false;
		foreach ($indexes as $name => $index) {
			$partial |= !!$index["partial"];
		}
		echo "<table>\n";
		$default_algorithm = first(driver()->indexAlgorithms($tableStatus));
		foreach ($indexes as $name => $index) {
			ksort($index["columns"]); // enforce correct columns order
			$print = array();
			foreach ($index["columns"] as $key => $val) {
				$print[] = "<i>" . h($val) . "</i>"
					. ($index["lengths"][$key] ? "(" . h($index["lengths"][$key]) . ")" : "")
					. ($index["descs"][$key] ? " DESC" : "")
				;
			}

			echo "<tr title='" . h($name) . "'>";
			echo "<th>" . h($index["type"]) . ($default_algorithm && $index['algorithm'] != $default_algorithm ? " (" . h($index['algorithm']) . ")" : "");
			echo "<td>" . implode(", ", $print) . ($index["invalid"] ? " <span class='error'>INVALID</span>" : "");
			if ($partial) {
				echo "<td>" . ($index['partial'] ? "<code class='sql jush-" . JUSH . "'>WHERE " . h($index['partial']) : "");
			}
			echo "\n";
		}
		echo "</table>\n";
	}

	/** Get the pattern for the name of a new object, empty string lets the database choose it
	* @param 'PRIMARY'|'UNIQUE'|'INDEX'|'FULLTEXT'|'SPATIAL'|'VECTOR'|'FOREIGN'|'CHECK'|'TRIGGER' $type
	* @return string {table}, {columns} joined by _ (UPDATE OF prefixed by _ in TRIGGER, none in CHECK), {timing} and {event} as first letters (e.g. biu) and {type} as row or statement in TRIGGER
	*/
	function namePattern(string $type): string {
		if ($type == "FOREIGN" || $type == "CHECK") {
			return "";
		}
		if ($type == "TRIGGER") {
			return "{table}_{timing}{event}";
		}
		return (JUSH == "sql" ? "" : "{table}_") . "{columns}";
	}

	/** Get HTML for choosing a column in the Select, Search and Sort boxes of select
	* @param string[] $columns selectable columns
	*/
	function selectColumnInput(string $attrs, array $columns, ?string $value = "", string $placeholder = ""): string {
		return select_input($attrs, $columns, $value, $placeholder);
	}

	/** Print columns box in select
	* @param list<string> $select result of selectColumnsProcess()[0]
	* @param string[] $columns selectable columns
	*/
	function selectColumnsPrint(array $select, array $columns): void {
		print_fieldset("select", lang(69), $select);
		$i = 0;
		$select[""] = array();
		foreach ($select as $key => $val) {
			$val = idx($_GET["columns"], $key, array());
			$column = adminer()->selectColumnInput(
				" name='columns[$i][col]' aria-labelledby='legend-select' data-default=''" . on('change', ($key !== "" ? 'selectFieldChange' : 'selectAddRow')),
				$columns,
				$val["col"]
			);
			echo "<div>" . (driver()->functions || driver()->grouping
				? html_select(
					"columns[$i][fun]",
					array(-1 => "") + array_filter(array(lang(70) => driver()->functions, lang(71) => driver()->grouping)),
					$val["fun"],
					" data-default=''" . on('change', ($key !== "" ? 'helpClose' : 'selectFunAddRow'))
						. on_help_value(' (.*)|$', '($1)'),
					'legend-select'
				) . "($column)"
				: $column
			) . "</div>\n";
			$i++;
		}
		echo "</div></fieldset>\n";
	}

	/** Print search box in select
	* @param list<string> $where result of selectSearchProcess()
	* @param string[] $columns selectable columns
	* @param Index[] $indexes
	* @param ?TableStatus $tableStatus
	*/
	function selectSearchPrint(array $where, array $columns, array $indexes, ?array $tableStatus = null): void {
		print_fieldset("search", lang(18), $where);
		foreach ($indexes as $i => $index) {
			if ($index["type"] == "FULLTEXT") {
				echo "<div>(<i>" . implode("</i>, <i>", array_map('Adminer\h', $index["columns"])) . "</i>) " . h(driver()->fulltextOperator);
				echo " <input type='search' name='fulltext[" . h($i) . "]' aria-labelledby='legend-search'"
					. " value='" . h(idx($_GET["fulltext"], $i)) . "' data-default=''" . on('input', 'selectFieldChange') . ">";
				echo (JUSH == 'sql' ? checkbox("boolean[$i]", 1, isset($_GET["boolean"][$i]), "BOOL") : '');
				echo "</div>\n";
			}
		}
		$operators = adminer()->operators($tableStatus);
		foreach (array_merge((array) $_GET["where"], array(array())) as $i => $val) {
			$i = number($i); // the key from the URL can contain anything, selectAddRow() creates keys like 01
			if (!$val || (("$val[col]$val[val]" != "" || preg_match('~NULL$~', $val["op"])) && in_array($val["op"], $operators))) {
				echo "<div>" . adminer()->selectColumnInput(
					" name='where[$i][col]' aria-labelledby='legend-search' data-default=''" . on('change', ($val ? 'selectFieldChange' : 'selectAddRow')),
					$columns,
					$val["col"],
					"(" . lang(72) . ")"
				);
				// the first operator is selected by the browser if none is
				echo html_select("where[$i][op]", $operators, $val["op"], " data-default='" . h(first($operators)) . "'" . on('change', 'selectFirstChange'), 'legend-search');
				echo "<input type='search' name='where[$i][val]' aria-labelledby='legend-search' value='" . h($val["val"]) . "' data-default=''"
					. on('input', 'selectFirstChange') . on('keydown', 'selectSearchKeydown') . on('search', 'selectSearchSearch') . ">";
				echo "</div>\n";
			}
		}
		echo "</div></fieldset>\n";
	}

	/** Print order box in select
	* @param list<string> $order result of selectOrderProcess()
	* @param string[] $columns selectable columns
	* @param Index[] $indexes
	*/
	function selectOrderPrint(array $order, array $columns, array $indexes): void {
		print_fieldset("sort", lang(73), $order);
		$i = 0;
		foreach ((array) $_GET["order"] as $key => $val) {
			if ($val != "") {
				echo "<div>" . adminer()->selectColumnInput(" name='order[$i]' aria-labelledby='legend-sort' data-default=''" . on('change', 'selectFieldChange'), $columns, $val);
				echo checkbox("desc[$i]", 1, isset($_GET["desc"][$key]), lang(74)) . "</div>\n";
				$i++;
			}
		}
		echo "<div>" . adminer()->selectColumnInput(" name='order[$i]' aria-labelledby='legend-sort' data-default=''" . on('change', 'selectAddRow'), $columns);
		echo checkbox("desc[$i]", 1, false, lang(74)) . "</div>\n";
		echo "</div></fieldset>\n";
	}

	/** Print limit box in select */
	function selectLimitPrint(int $limit): void {
		echo "<fieldset><legend id='legend-limit'>" . lang(75) . "</legend><div>"; // <div> for easy styling
		// data-default - the same value as in selectLimitProcess()
		// 0 is printed as an empty value, both mean no limit
		echo "<input type='number' name='limit' class='size' aria-labelledby='legend-limit' value='" . h($limit ?: "") . "' data-default='50'" . on('input', 'selectFieldChange') . ">";
		echo "</div></fieldset>\n";
	}

	/** Print text length box in select
	* @param numeric-string $text_length result of selectLengthProcess()
	*/
	function selectLengthPrint(string $text_length): void {
		echo "<fieldset><legend id='legend-length'>" . lang(76) . "</legend><div>";
		// data-default - the same value as in selectLengthProcess()
		echo "<input type='number' name='text_length' class='size' aria-labelledby='legend-length' value='" . h($text_length) . "' data-default='100'>";
		echo "</div></fieldset>\n";
	}

	/** Print action box in select
	* @param Index[] $indexes
	*/
	function selectActionPrint(array $indexes): void {
		echo "<fieldset><legend>" . lang(77) . "</legend><div>";
		echo "<input type='submit' value='" . lang(69) . "'>";
		echo " <span id='noindex' title='" . lang(78) . "'></span>";
		echo "<script" . nonce() . ">\n";
		echo "const indexColumns = ";
		$columns = array();
		foreach ($indexes as $index) {
			$current_key = reset($index["columns"]);
			if ($index["type"] != "FULLTEXT" && $current_key) {
				$columns[$current_key] = 1;
			}
		}
		$columns[""] = 1;
		foreach ($columns as $key => $val) {
			json_row($key);
		}
		echo ";\n";
		echo "selectFieldChange.call(qs('#form')['select']);\n";
		echo "</script>\n";
		echo "</div></fieldset>\n";
	}

	/** Print command box in select
	* @return bool whether to print default commands
	*/
	function selectCommandPrint(): bool {
		return !information_schema(DB);
	}

	/** Print import box in select
	* @return bool whether to print default import
	*/
	function selectImportPrint(): bool {
		return !information_schema(DB);
	}

	/** Print extra text in the end of a select form
	* @param string[] $emailFields fields holding e-mails
	* @param string[] $columns selectable columns
	*/
	function selectEmailPrint(array $emailFields, array $columns): void {
	}

	/** Process columns box in select
	* @param string[] $columns selectable columns
	* @param Index[] $indexes
	* @return list<list<string>> [[select_expressions], [group_expressions]]
	*/
	function selectColumnsProcess(array $columns, array $indexes): array {
		$select = array(); // select expressions, empty for *
		$group = array(); // expressions without aggregation - will be used for GROUP BY if an aggregation function is used
		foreach ((array) $_GET["columns"] as $key => $val) {
			if ($val["fun"] == "count" || ($val["col"] != "" && (!$val["fun"] || in_array($val["fun"], driver()->functions) || in_array($val["fun"], driver()->grouping)))) {
				$select[$key] = apply_sql_function($val["fun"], ($val["col"] != "" ? idf_escape($val["col"]) : "*"));
				if (!in_array($val["fun"], driver()->grouping)) {
					$group[] = $select[$key];
				}
			}
		}
		return array($select, $group);
	}

	/** Process search box in select
	* @param Field[] $fields
	* @param Index[] $indexes
	* @param ?TableStatus $tableStatus
	* @return list<string> expressions to join by AND
	*/
	function selectSearchProcess(array $fields, array $indexes, ?array $tableStatus = null): array {
		$return = array();
		foreach ($indexes as $i => $index) {
			if ($index["type"] == "FULLTEXT" && idx($_GET["fulltext"], $i) != "") {
				$return[] = driver()->fulltextSql($i, $index, $_GET["fulltext"][$i], isset($_GET["boolean"][$i]));
			}
		}
		$operators = adminer()->operators($tableStatus);
		foreach ((array) $_GET["where"] as $key => $val) {
			// the form doesn't send the fields holding the default value, the first operator is preselected by the browser
			$val += array("col" => "", "op" => first($operators), "val" => "");
			$_GET["where"][$key] = $val; // used also by selectSearchPrint() and by the COUNT(*) links
			$col = $val["col"];
			if (("$col$val[val]" != "" || preg_match('~NULL$~', $val["op"])) && in_array($val["op"], $operators)) {
				if ($val["op"] == "SQL" && (!$_POST || !verify_token())) {
					SqlDb::$untrusted = true; // the condition can be sent by GET which is not protected by the CSRF token
				}
				$conds = array();
				foreach (($col != "" ? array($col => idx($fields, $col, array())) : $fields) as $name => $field) {
					if ($col != "" || is_searchable($field, $val)) { // search anywhere
						$conds[] = adminer()->selectSearchCondition(driver()->convertSearch(idf_escape($name), $val, $field), $val["op"], $val["val"]);
					}
				}
				$return[] =
					(count($conds) == 1 ? $conds[0] :
					($conds ? "(" . implode(" OR ", $conds) . ")" :
					"1 = 0"
				));
			}
		}
		return $return;
	}

	/** Create SQL condition from one row of the search box in select
	* @param string $column SQL expression, e.g. the escaped column passed through Driver::convertSearch()
	* @param string $op one of operators()
	*/
	function selectSearchCondition(string $column, string $op, string $val): string {
		if (preg_match('~IN$~', $op)) {
			return "$column $op " . ($val != "" ? process_in($val) : "(NULL)");
		}
		if ($op == "BETWEEN") {
			return "$column $op " . process_between($val);
		}
		if ($op == "SQL") {
			return "$column $val"; // SQL injection
		}
		if (preg_match('~^(I?LIKE) %%$~', $op, $match)) {
			// the searched value is compared with the value displayed in select, so it is not passed through unconvert_field()
			return "$column $match[1] " . q("%$val%");
		}
		if ($op == "FIND_IN_SET") {
			return "$op(" . q($val) . ", $column)";
		}
		return "$column $op" . (!preg_match('~NULL$~', $op) ? " " . q($val) : "");
	}

	/** Process order box in select
	* @param Field[] $fields
	* @param Index[] $indexes
	* @return list<string> expressions to join by comma
	*/
	function selectOrderProcess(array $fields, array $indexes): array {
		$return = array();
		foreach ((array) $_GET["order"] as $key => $val) {
			if ($val != "") {
				// a backslash escapes the closing quote in ClickHouse
				// only the functions offered by Adminer, the link can come from another site
				$function = preg_match('~^((COUNT\(DISTINCT |([A-Z0-9_]+)\()(`(?:[^`\\\\]|``)+`|"(?:[^"\\\\]|"")+")\)|COUNT\(\*\))$~', $val, $match)
					&& ($match[3] == "" || in_array(strtolower($match[3]), array_merge(driver()->functions, driver()->grouping)))
				;
				$return[] = ($function ? $val : idf_escape($val))
					. (isset($_GET["desc"][$key]) ? " DESC" . (JUSH == 'pgsql' && (!isset($fields[$val]) || $fields[$val]["null"]) ? " NULLS LAST" : "") : "")
				;
			}
		}
		return $return;
	}

	/** Process limit box in select */
	function selectLimitProcess(): int {
		return (isset($_GET["limit"]) ? intval($_GET["limit"]) : 50);
	}

	/** Process length box in select
	* @return numeric-string number of characters to shorten texts, will be escaped, empty string means unlimited
	*/
	function selectLengthProcess(): string {
		return (isset($_GET["text_length"]) ? "$_GET[text_length]" : "100");
	}

	/** Process extras in select form
	* @param string[] $where AND conditions
	* @param list<ForeignKey>[] $foreignKeys
	* @return bool true if processed, false to process other parts of form
	*/
	function selectEmailProcess(array $where, array $foreignKeys): bool {
		return false;
	}

	/** Build SQL query used in select
	* @param list<string> $select result of selectColumnsProcess()[0]
	* @param list<string> $where result of selectSearchProcess()
	* @param list<string> $group result of selectColumnsProcess()[1]
	* @param list<string> $order result of selectOrderProcess()
	* @param int $limit result of selectLimitProcess()
	* @param int $page index of page starting at zero
	* @return string empty string to use default query
	*/
	function selectQueryBuild(array $select, array $where, array $group, array $order, int $limit, ?int $page): string {
		return "";
	}

	/** Send a request to the database server, called for every query including the internal ones
	* @param callable(): mixed $callback sends the request and returns its result
	* @return mixed the result of $callback
	*/
	function executeQuery(string $query, callable $callback) {
		// $query also describes the requests of non-SQL drivers and API calls like beginning a transaction
		return $callback();
	}

	/** Query printed after execution in the message
	* @param string $query executed query
	* @param string $time elapsed time
	*/
	function messageQuery(string $query, string $time, bool $failed = false): string {
		restart_session();
		$history = &get_session("queries");
		if (!idx($history, $_GET["db"])) {
			$history[$_GET["db"]] = array();
		}
		if (strlen($query) > 1e6) {
			$query = preg_replace('~[\x80-\xFF]+$~', '', substr($query, 0, 1e6)) . "\n…"; // [\x80-\xFF] - valid UTF-8, \n - can end by one-line comment
		}
		$history[$_GET["db"]][] = array($query, time(), $time); // not DB - $_GET["db"] is changed in database.inc.php //! respect $_GET["ns"]
		$sql_id = "sql-" . count($history[$_GET["db"]]);
		$return = "<a href='#$sql_id' class='toggle'>" . lang(79) . "</a> " . copy_icon() . "\n";
		if (!$failed && ($warnings = driver()->warnings())) {
			$id = "warnings-" . count($history[$_GET["db"]]);
			$return = "<a href='#$id' class='toggle'>" . lang(62) . "</a>, $return<div id='$id' class='hidden'>\n$warnings</div>\n";
		}
		return " <span class='time'>" . @date("H:i:s") . "</span>" // @ - time zone may be not set
			. " $return<div id='$sql_id' class='hidden'><pre><code class='jush-" . JUSH . "'"
			. (utf8_length($query) > 1e4 ? " data-full='" . h($query) . "'" : "")
			. ">" . shorten_utf8($query, 1e4) . "</code></pre>"
			. ($time ? " <span class='time'>($time)</span>" : '')
			. (support("sql")
				? '<p><a href="' . h(str_replace("db=" . url_escape(DB), "db=" . url_escape($_GET["db"]), ME) . 'sql=&history=' . (count($history[$_GET["db"]]) - 1)) . '">' . lang(20) . '</a>'
				: '')
			. '</div>'
		;
	}

	/** Get HTML of the last error message; the raw message is in connection()->error */
	function error(): string {
		return error(); // the function defined by the driver, not this method
	}

	/** Print before edit form
	* @param Field[] $fields
	* @param mixed $row
	* @param string $query query which got the row
	* @param string $time output of format_time()
	*/
	function editRowPrint(string $table, array $fields, $row, ?bool $update, string $query = '', string $time = ''): void {
		// some drivers get the row without a query; the query selects a single row so there's no point in editing it
		echo ($query != ""
			? "<p><code class='sql jush-" . JUSH . "'>" . h(str_replace("\n", " ", $query)) . "</code> <span class='time'>($time)</span>\n"
			: ""
		);
	}

	/** Functions displayed in edit form
	* @param Field|array{null:bool} $field
	* @return string[]
	*/
	function editFunctions(array $field): array {
		$return = ($field["null"] ? "NULL/" : "");
		$has_value = isset($_GET["select"]) || where($_GET); // the field displays a value to modify, which is also the case in Clone
		foreach (array(driver()->insertFunctions, driver()->editFunctions) as $key => $functions) {
			if (!$key || (!isset($_GET["call"]) && $has_value)) { // relative functions
				foreach ($functions as $pattern => $val) {
					if (!$pattern || preg_match("~$pattern~", $field["type"])) {
						$return .= "/$val";
					}
				}
			}
			if ($key && $functions && !preg_match('~set|bool~', $field["type"]) && !is_blob($field)) {
				$return .= "/SQL";
			}
		}
		if ($field["auto_increment"] && !$has_value) {
			$return = lang(67);
		}
		return explode("/", $return);
	}

	/** Get options to display edit field
	* @param ?string $table null in call.inc.php
	* @param Field $field
	* @param string $attrs attributes to use inside the tag
	* @param string|string[]|false|null $value false means original value
	* @return string custom input field or empty string for default
	*/
	function editInput(?string $table, array $field, string $attrs, $value): string {
		if ($field["type"] == "enum") {
			return (isset($_GET["select"]) ? "<label><input type='radio'$attrs value='orig' checked><i>" . lang(12) . "</i></label> " : "")
				. enum_input("radio", $attrs, $field, $value, "NULL")
			;
		}
		return "";
	}

	/** Get hint for edit field
	* @param ?string $table null in call.inc.php
	* @param Field $field
	*/
	function editHint(?string $table, array $field, ?string $value): string {
		return "";
	}

	/** Process sent input
	* @param Field $field
	* @return string expression to use in a query
	*/
	function processInput(array $field, string $value, ?string $function = ""): string {
		if ($function == "SQL") {
			return $value; // SQL injection
		}
		$name = $field["field"];
		$return = q($value);
		if (preg_match('~^(now|getdate|uuid)$~', $function)) {
			$return = "$function()";
		} elseif (preg_match('~^current_(date|timestamp)$~', $function)) {
			$return = $function;
		} elseif (preg_match('~^([+-]|\|\|)$~', $function)) {
			$return = idf_escape($name) . " $function $return";
		} elseif (preg_match('~^[+-] interval$~', $function)) {
			$return = idf_escape($name) . " $function " . (preg_match("~^(\\d+|'[0-9.: -]') [A-Z_]+\$~i", $value) && JUSH != "pgsql" ? $value : $return);
		} elseif (preg_match('~^(addtime|subtime|concat)$~', $function)) {
			$return = "$function(" . idf_escape($name) . ", $return)";
		} elseif (preg_match('~^(md5|sha1|password|encrypt)$~', $function)) {
			$return = "$function($return)";
		}
		return unconvert_field($field, $return);
	}

	/** Return export output options
	* @return string[]
	*/
	function dumpOutput(): array {
		$return = array('text' => lang(80), 'file' => lang(81));
		if (function_exists('gzencode')) {
			$return['gz'] = 'gzip';
		}
		return $return;
	}

	/** Return export format options
	* @return string[] empty to disable export
	*/
	function dumpFormat(): array {
		return (support("dump") ? array('sql' => 'SQL') : array()) + array('csv' => 'CSV,', 'csv;' => 'CSV;', 'tsv' => 'TSV');
	}

	/** Print HTML code in the export form
	* @return void prints data
	*/
	function dumpPrint(): void {
	}

	/** Export database structure
	* @return void prints data
	*/
	function dumpDatabase(string $db): void {
	}

	/** Export table structure
	* @param int $is_view 0 table, 1 view, 2 temporary view table
	* @return void prints data
	*/
	function dumpTable(string $table, string $style, int $is_view = 0): void {
		if ($_POST["format"] != "sql") {
			echo "\xef\xbb\xbf"; // UTF-8 byte order mark
			if ($style) {
				dump_csv(array_keys(fields($table)));
			}
		} else {
			if ($is_view == 2) {
				$fields = array();
				foreach (fields($table) as $name => $field) {
					$fields[] = idf_escape($name) . " " . full_type_sql($field);
				}
				$create = "CREATE TABLE " . table($table) . " (" . implode(", ", $fields) . ")";
			} else {
				$create = create_sql($table, $_POST["auto_increment"], $style);
			}
			set_utf8mb4($create);
			if ($style && $create) {
				if (($style == "DROP+CREATE" && !function_exists('Adminer\drop_sql')) || $is_view == 1) { // drop_sql() drops all tables at the beginning of the export
					echo "DROP " . ($is_view == 2 ? "VIEW" : "TABLE") . " IF EXISTS " . table($table) . ";\n";
				}
				if ($is_view == 1) {
					$create = remove_definer($create);
				}
				echo "$create;\n\n";
			}
		}
	}

	/** Export table data
	* @param string $query empty to select the rows by Driver::select() from the parts below
	* @param list<string> $select
	* @param list<string> $where
	* @param list<string> $group
	* @param list<string> $order
	* @return void prints data
	*/
	function dumpData(string $table, string $style, string $query, array $select = array(), array $where = array(), array $group = array(), array $order = array()): void {
		if ($style) {
			$max_packet = (JUSH == "sqlite" ? 0 : 1048576); // default, minimum is 1024
			$fields = array();
			$identity_insert = false;
			if ($_POST["format"] == "sql") {
				// truncating right before the inserts keeps the other tables filled if the import fails
				if ($style == "TRUNCATE+INSERT" && !function_exists('Adminer\truncate_all_sql')) {
					echo truncate_sql($table) . ";\n";
				}
				$fields = fields($table);
				if (JUSH == "mssql") {
					foreach ($fields as $field) {
						if ($field["auto_increment"]) {
							echo "SET IDENTITY_INSERT " . table($table) . " ON;\n";
							$identity_insert = true;
							break;
						}
					}
				}
			}
			// the query is used by the SQL command page, which exports a result belonging to no table, and by the UNION in select
			$result = ($query != ""
				? connection()->query($query, 1) // 1 - MYSQLI_USE_RESULT
				: driver()->select($table, ($select ?: array("*")), $where, $group, $order, 0) // 0 - all rows
			);
			if ($result) {
				$insert = "";
				$buffer = "";
				$keys = array();
				$generated = array();
				$overriding = "";
				$suffix = "";
				$fetch_function = ($table != '' ? 'fetch_assoc' : 'fetch_row');
				$count = 0;
				while ($row = $result->$fetch_function()) {
					if (!$keys) {
						$values = array();
						foreach ($row as $val) {
							$field = $result->fetch_field();
							// MS SQL rowversion can't be inserted; MySQL privileges are the user's, so they don't mark such a column
							if (idx($fields[$field->name], 'generated') || (JUSH == "mssql" && isset($fields[$field->name]) && !isset($fields[$field->name]["privileges"]["insert"]))) {
								$generated[$field->name] = true;
								continue;
							}
							$keys[] = $field->name;
							if (JUSH == "pgsql" && isset($fields[$field->name]) && is_identity_always($fields[$field->name])) {
								$overriding = " OVERRIDING SYSTEM VALUE";
							}
							$key = idf_escape($field->name);
							$values[] = "$key = VALUES($key)";
						}
						$suffix = ($style == "INSERT+UPDATE" ? "\nON DUPLICATE KEY UPDATE " . implode(", ", $values) : "") . ";\n";
					}
					foreach ($row as $key => $val) {
						if (is_array($val)) { // nested values of the document drivers, printed as tables by select_value()
							$row[$key] = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
						}
					}
					if ($_POST["format"] != "sql") {
						if ($style == "table") {
							dump_csv($keys);
							$style = "INSERT";
						}
						dump_csv($row);
					} else {
						if (!$insert) {
							$insert = "INSERT INTO " . table($table) . " (" . implode(", ", array_map('Adminer\idf_escape', $keys)) . ")$overriding VALUES";
						}
						foreach ($row as $key => $val) {
							if ($generated[$key]) {
								unset($row[$key]);
								continue;
							}
							$field = $fields[$key];
							$row[$key] = ($val === null ? "NULL"
								: ($val === false ? 0
								: unconvert_field($field, preg_match(number_type(), $field["type"]) && !preg_match('~\[~', $field["full_type"]) && is_numeric($val)
									? $val
									: (!is_blob($field) || is_utf8($val) ? q($val) : driver()->quoteBinary($val)))
							));
						}
						$s = ($max_packet ? "\n" : " ") . "(" . implode(",\t", $row) . ")";
						if (!$buffer) {
							$buffer = $insert . $s;
						} elseif (
							JUSH == 'mssql'
							? $count % 1000 != 0 // https://learn.microsoft.com/en-us/sql/t-sql/queries/table-value-constructor-transact-sql#limitations-and-restrictions
							: strlen($buffer) + 4 + strlen($s) + strlen($suffix) < $max_packet // 4 - length specification
						) {
							$buffer .= ",$s";
						} else {
							echo $buffer . $suffix;
							$buffer = $insert . $s;
						}
					}
					$count++;
				}
				if ($buffer) {
					echo $buffer . $suffix;
				}
			} elseif ($_POST["format"] == "sql") {
				echo "-- " . str_replace("\n", " ", connection()->error) . "\n";
			} else {
				dump_csv(array(connection()->error));
			}
			if ($identity_insert) {
				echo "SET IDENTITY_INSERT " . table($table) . " OFF;\n";
			}
		}
	}

	/** Set export filename
	* @return string filename without extension
	*/
	function dumpFilename(string $identifier): string {
		return friendly_url($identifier != "" ? $identifier : (SERVER ?: "localhost"));
	}

	/** Send headers for export
	* @return string extension
	*/
	function dumpHeaders(string $identifier, bool $multi_table = false): string {
		$output = $_POST["output"];
		$ext = (preg_match('~sql~', $_POST["format"]) ? "sql" : ($multi_table ? "tar" : "csv")); // multiple CSV packed to TAR
		header("Content-Type: " .
			($output == "gz" ? "application/x-gzip" :
			($ext == "tar" ? "application/x-tar" :
			($ext == "sql" || $output != "file" ? "text/plain" : "text/csv") . "; charset=utf-8"
		)));
		if ($output == "gz") {
			ob_start(function ($string) {
				// ob_start() callback receives an optional parameter $phase but gzencode() accepts optional parameter $level
				return gzencode($string);
			}, 1e6);
		}
		return $ext;
	}

	/** Print text after export
	* @return void prints data
	*/
	function dumpFooter(): void {
		if ($_POST["format"] == "sql") {
			echo "-- " . gmdate("Y-m-d H:i:s e") . "\n";
		}
	}

	/** Set the path of the file for webserver load
	* @return string path of the sql dump file
	*/
	function importServerPath(): string {
		return "adminer.sql";
	}

	/** Print fieldsets with other import formats
	* @return void prints data
	*/
	function importPrint(): void {
	}

	/** Import data sent to the import form and print the result
	* @return bool whether the data was imported, false to import them as SQL commands
	*/
	function importProcess(): bool {
		return false;
	}

	/** Print homepage
	* @return bool whether to print default homepage
	*/
	function homepage(): bool {
		echo '<p class="links">' . ($_GET["ns"] == "" && support("database") ? '<a href="' . h(ME) . 'database=">' . lang(82) . "</a>\n" : "");
		echo (support("scheme") ? "<a href='" . h(ME) . "scheme='>" . ($_GET["ns"] != "" ? lang(83) : lang(84)) . "</a>\n" : "");
		echo ($_GET["ns"] !== "" ? '<a href="' . h(ME) . 'schema=">' . lang(85) . "</a>\n" : "");
		echo (support("privileges") ? "<a href='" . h(ME) . "privileges='>" . lang(86) . "</a>\n" : "");
		if ($_GET["ns"] !== "") {
			echo (support("routine") ? "<a href='#routines'>" . lang(87) . "</a>\n" : "");
			echo (support("sequence") ? "<a href='#sequences'>" . lang(88) . "</a>\n" : "");
			echo (support("type") ? "<a href='#user-types'>" . lang(0) . "</a>\n" : "");
			echo (support("event") ? "<a href='#events'>" . lang(89) . "</a>\n" : "");
		}
		return true;
	}

	/** Print navigation after Adminer title
	* @param string $missing can be "auth" if there is no database connection, "db" if there is no database selected, "ns" with invalid schema
	*/
	function navigation(string $missing): void {
		echo "<h1>" . adminer()->name() . " <span class='version'>" . VERSION;
		$new_version = $_COOKIE["adminer_version"];
		$version = (version_compare(VERSION, $new_version) < 0 ? h($new_version) : "") . version_iframe();
		echo " <a href='https://www.adminer.org/#download'" . target_blank() . " id='version'" . ($version ? "" : " hidden") . ">$version</a>";
		echo "</span></h1>\n";
		// this is matched by compile.php
		switch_lang();
		if ($missing == "auth") {
			$output = "";
			foreach ((array) $_SESSION["pwds"] as $vendor => $servers) {
				foreach ($servers as $server => $usernames) {
					$name = h(get_setting("vendor-$vendor-$server") ?: get_driver($vendor));
					foreach ($usernames as $username => $password) {
						if ($name && $password !== null) {
							$dbs = $_SESSION["db"][$vendor][$server][$username];
							foreach (($dbs ? array_keys($dbs) : array("")) as $db) {
								$output .= "<li><a href='" . h(auth_url($vendor, $server, $username, $db)) . "'>($name) "
									. h("$username@")
									. ($server != "" ? adminer()->serverName($server) : "")
									. h($db != "" ? " - $db" : "")
									. "</a>\n"
								;
							}
						}
					}
				}
			}
			if ($output) {
				echo "<ul id='logins'" . on('mouseover', 'menuOver') . on('mouseout', 'menuOut') . ">\n$output</ul>\n";
			}
		} else {
			$tables = array();
			if ($_POST && !$missing && DB != "") {
				// the SQL command or an action failed in the middle could switch the database or the schema
				connection()->select_db(DB);
				if (support("scheme") && $_GET["ns"] != "") {
					set_schema($_GET["ns"]);
				}
			}
			if ($_GET["ns"] !== "" && !$missing && DB != "") {
				$tables = table_status('', true);
			}
			adminer()->syntaxHighlighting($tables);
			adminer()->databasesPrint($missing);
			$actions = array();
			if (DB == "" || !$missing) {
				if (support("sql")) {
					$actions['sql'] = "<a href='" . h(ME) . "sql='" . bold(isset($_GET["sql"]) && !isset($_GET["import"])) . ">" . lang(79) . "</a>";
					$actions['import'] = "<a href='" . h(ME) . "import='" . bold(isset($_GET["import"])) . ">" . lang(90) . "</a>";
				}
				$actions['dump'] = "<a href='" . h(ME) . "dump=" . url_escape(isset($_GET["table"]) ? $_GET["table"] : $_GET["select"]) . "' id='dump'"
					. bold(isset($_GET["dump"])) . ">" . lang(91) . "</a>";
			}
			$in_db = $_GET["ns"] !== "" && !$missing && DB != "";
			if ($in_db && function_exists('Adminer\alter_table')) {
				$actions['create'] = '<a href="' . h(ME) . 'create="' . bold($_GET["create"] === "") . ">" . lang(92) . "</a>";
			}
			$actions = adminer()->menuActions($actions, $missing);
			echo ($actions ? "<p class='links'>\n" . implode("\n", $actions) . "\n" : "");
			$sections = array(); // the sections and the links of the database and server pages offered by the Ctrl+K box
			if ($in_db) {
				if (function_exists('Adminer\alter_table')) {
					$sections[] = array(lang(92), ME . "create=");
				}
				if (support("view")) {
					$sections[] = array(lang(93), ME . "view=");
				}
				$sections[] = array(lang(85), ME . "schema=");
				$features = array(
					'routine' => array('routines', lang(87)),
					'sequence' => array('sequences', lang(88)),
					'type' => array('user-types', lang(0)),
					'event' => array('events', lang(89)),
				);
				foreach ($features as $feature => $section) {
					if (support($feature)) {
						$sections[] = array($section[1], substr(ME, 0, -1) . "#$section[0]");
					}
				}
			}
			if (DB != "" && !$missing && support("extension")) { // the extensions are on the page of the database without a schema
				$sections[] = array(lang(94), preg_replace('~&ns=[^&]*~', '', ME) . "ns=#extensions");
			}
			$server_pages = array(
				'privileges' => lang(86),
				'processlist' => lang(95),
				'variables' => lang(96),
				'status' => lang(97),
			);
			foreach ($server_pages as $key => $val) {
				if (support($key)) {
					$sections[] = array($val, preg_replace('~&(db|ns)=[^&]*~', '', ME) . "$key=");
				}
			}
			// unshift() - before the links added by plugins, whose hooks run first
			echo ($sections ? script("jumpSections.unshift(..." . json_encode($sections, JSON_UNESCAPED_UNICODE) . ");") : "");
			if ($in_db) {
				if ($tables) {
					adminer()->tablesPrint($tables);
				} else {
					echo "<p class='message'>" . lang(19) . "</p>\n";
				}
			}
		}
	}

	/** Set up syntax highlight for code and <textarea>
	* @param TableStatus[] $tables
	*/
	function syntaxHighlighting(array $tables): void {
		echo script_src(preg_replace("~\\?.*~", "", ME) . "?file=jush.js&version=6.3.3+dc69754c", true);
		$module = preg_replace('~<(?=/script)~i', '<\\', Driver::jushModule()); // it would close the inline <script>
		// a released driver plugin carries its module inline; unlike jush.js the inline script is not deferred so it has to wait for it
		echo ($module ? script("addEventListener('DOMContentLoaded', () => {\n$module\n});") : "");
		if (support("sql")) {
			echo "<script" . nonce() . ">\n";
			if ($tables) {
				$links = array();
				foreach ($tables as $table => $type) {
					$links[] = js_escape_re($table);
				}
				echo "var jushLinks = { " . JUSH . ":";
				json_row(js_escape(ME) . (support("table") ? "table" : "select") . '=$&', '/\b(?<!\$)(' . implode('|', $links) . ')(?!\$)\b/g', false); // $ is used in PostgreSQL as part of name
				// routines() is slow so it is called only on the pages printing SQL where a routine name can appear
				$sql_pages = array("sql", "check", "event", "procedure", "trigger", "view", "type", "table", "processlist"); // ?function= sets ?procedure=
				if (support("routine") && array_intersect_key($_GET, array_flip($sql_pages))) {
					foreach (routines() as $row) {
						json_row(js_escape(ME) . 'function=' . url_escape($row["SPECIFIC_NAME"]) . '&name=$&', '/\b' . js_escape_re($row["ROUTINE_NAME"]) . '(?=["`\]]?\()/g', false);
					}
				}
				json_row('');
				echo "};\n";
				foreach (array("bac", "bra", "sqlite_quo", "mssql_bra") as $val) {
					echo "jushLinks.$val = jushLinks." . JUSH . ";\n";
				}
				if (array_intersect_key($_GET, array_flip(array("sql", "check", "event", "procedure", "trigger", "view")))) { // the pages editing SQL in a <textarea>
					// a trigger cannot return a result set nor commit, a check constraint is an expression, a view is a single SELECT
					$statements = (isset($_GET["trigger"]) ? array('INSERT INTO', 'UPDATE', 'DELETE FROM')
						: (isset($_GET["check"]) ? array()
						: (isset($_GET["view"]) ? array('SELECT') : null)));
					$autocomplete = Driver::jushAutocomplete($tables, $statements);
					echo ($autocomplete ? "addEventListener('DOMContentLoaded', () => { autocompleter = $autocomplete; });\n" : "");
				}
			}
			echo "</script>\n";
		}
		echo script("syntaxHighlighting('" . doc_version() . "', '" . connection()->flavor . "');");
	}

	/** Print databases list in menu */
	function databasesPrint(string $missing): void {
		if (support("single_db")) {
			return; // there is nothing to choose from, the only database is available in the breadcrumb
		}
		$databases = adminer()->databases();
		if (DB && $databases && !in_array(DB, $databases)) {
			array_unshift($databases, DB);
		}
		echo "<form>\n<p id='dbs'>\n";
		hidden_fields_get();
		$db_events = on('mousedown', 'dbMouseDown') . on('change', 'dbChange');
		echo "<label title='" . lang(17) . "'>" . lang(98) . ": " . ($databases
			? html_select("db", array("" => "") + group_system($databases), DB, $db_events)
			: "<input name='db' value='" . h(DB) . "' autocapitalize='off' size='19'>\n"
		) . "</label>";
		echo "<input type='submit' value='" . lang(31) . "'" . ($databases ? " class='hidden'" : "") . ">\n";
		if (support("scheme")) {
			if ($missing != "db" && DB != "") {
				echo "<br><label>" . lang(16) . ": " . html_select("ns", array("" => "") + group_system(adminer()->schemas(), true), $_GET["ns"], $db_events) . "</label>";
			}
		}
		foreach (array("import", "sql", "schema", "dump", "privileges") as $val) {
			if (isset($_GET[$val])) {
				echo input_hidden($val);
				break;
			}
		}
		echo "</p></form>\n";
	}

	/** Print table list in menu
	* @param string[] $actions
	* @return string[]
	*/
	function menuActions(array $actions, string $missing): array {
		return $actions;
	}

	/** Print table list in menu
	* @param TableStatus[] $tables
	*/
	function tablesPrint(array $tables): void {
		echo "<ul id='tables'" . on('mouseover', 'menuOver') . on('mouseout', 'menuOut') . ">";
		foreach ($tables as $table => $status) {
			$table = "$table"; // do not highlight "0" as active everywhere
			$name = adminer()->tableName($status);
			if ($name != "" && !$status["dependent"]) {
				echo '<li><a href="' . h(ME) . 'select=' . url_escape($table) . '"'
					. bold($_GET["select"] == $table || $_GET["edit"] == $table, "select hover")
					. " title='" . lang(57) . "'>" . lang(13) . "</a> "
				;
				echo (support("table") || support("indexes")
					? '<a href="' . h(ME) . 'table=' . url_escape($table) . '"'
						. bold(
							in_array($table, array($_GET["table"], $_GET["create"], $_GET["indexes"], $_GET["foreign"], $_GET["trigger"], $_GET["check"], $_GET["view"])),
							(is_view($status) ? "view" : "structure")
						)
						. " title='" . lang(58) . "'>$name</a>"
					: "<span>$name</span>"
				) . "\n";
			}
		}
		echo "</ul>\n";
	}

	/** Get server variables
	* @return list<string[]> [[$name, $value]]
	*/
	function showVariables(): array {
		return show_variables();
	}

	/** Get status variables
	* @return list<string[]> [[$name, $value]]
	*/
	function showStatus(): array {
		return show_status();
	}

	/** Get process list
	* @return list<string[]> [$row]
	*/
	function processList(): array {
		return process_list();
	}

	/** Kill a process
	* @param numeric-string $id
	* @return Result|bool
	*/
	function killProcess(string $id) {
		return kill_process($id);
	}

	/** Format a size in bytes of tables, indexes and databases
	* @param float|numeric-string $val
	* @return string HTML code
	*/
	function formatSizeValue($val): string {
		return format_number($val);
	}
}

?>
<?php
class Plugins {
	// these hooks expect the value to be appended to the result
	/** @var true[] */ private static array $append = array(
		'backwardKeys' => true,
		'config' => true,
		'dumpFormat' => true,
		'dumpOutput' => true,
		'editFunctions' => true,
		'editRowPrint' => true,
	);

	/** @var list<object> @visibility protected(set) */ public array $plugins;
	/** @var list<Plugin> @visibility protected(set) */ public array $disabled = array(); // optional plugins switched off
	/** @var string[] @visibility protected(set) */ public array $drivers = array(); // [id => name] of drivers registered by plugins
	/** @var string[] @visibility protected(set) */ public array $driverFiles = array(); // [id => filename] of files which registered a driver
	/** @visibility protected(set) */ public string $error = ''; // HTML
	/** @var list<object>[] */ private array $hooks = array();

	/** Register plugins
	* @param ?mixed[] $plugins object instances or null to autoload plugins from adminer-plugins/, non-objects are reported and skipped
	*/
	function __construct(?array $plugins) {
		$drivers = SqlDriver::$drivers; // bundled drivers, plugin drivers are registered below
		$help = " href='https://www.adminer.org/plugins/#use'" . target_blank();
		if ($plugins === null) {
			$plugins = array();
			$basename = "adminer-plugins";
			if (is_dir($basename)) {
				foreach (glob("$basename/*.php") as $filename) {
					$file_drivers = SqlDriver::$drivers;
					$this->includeOnce($filename);
					foreach (array_diff_key(SqlDriver::$drivers, $file_drivers) as $id => $name) {
						$this->driverFiles[$id] = $filename;
					}
				}
			}
			if (file_exists("$basename.php")) {
				$include = $this->includeOnce("$basename.php"); // example: return array(new AdminerLoginOtp($secret));
				if (is_array($include)) {
					foreach ($include as $key => $plugin) {
						$plugins[is_object($plugin) ? get_class($plugin) : $key] = $plugin;
					}
				} else {
					$this->error .= lang(99, "<b>$basename.php</b>", $help) . "<br>";
				}
			}
			foreach (get_declared_classes() as $class) {
				if (!$plugins[$class] && (preg_match('~^Adminer\w~i', $class) || is_subclass_of($class, 'Adminer\Plugin'))) {
					// we need to use reflection because PHP 7.1 throws ArgumentCountError for missing arguments but older versions issue a warning
					$reflection = new \ReflectionClass($class);
					$constructor = $reflection->getConstructor();
					if ($constructor && $constructor->getNumberOfRequiredParameters()) {
						$this->error .= lang(100, $help, "<b>$class</b>", "<b>$basename.php</b>") . "<br>";
					} else {
						$plugins[$class] = new $class;
					}
				}
			}
		}
		$invalid = array_filter($plugins, function ($plugin) {
			return !is_object($plugin); // e.g. include of a file without return statement evaluates to 1
		});
		if ($invalid) {
			$this->error .= lang(101, $help) . "<br>";
			$plugins = array_diff_key($plugins, $invalid);
		}

		$switched = get_setting("plugins", "adminer_config"); // saved by AdminerConfig
		foreach ($plugins as $key => $plugin) {
			if ($plugin instanceof Plugin && $plugin::$optional) {
				$state = idx($switched, get_class($plugin));
				if ($state !== null ? !$state : !$plugin->enabled) {
					$this->disabled[] = $plugin;
					unset($plugins[$key]);
				}
			}
		}

		$this->drivers = array_diff_key(SqlDriver::$drivers, $drivers);
		$this->plugins = $plugins;

		$adminer = new Adminer;
		$plugins[] = $adminer;
		$reflection = new \ReflectionObject($adminer);
		foreach ($reflection->getMethods() as $method) {
			foreach ($plugins as $plugin) {
				$name = $method->getName();
				if (method_exists($plugin, $name)) {
					$this->hooks[$name][] = $plugin;
				}
			}
		}
	}

	/** Separate function to not overwrite local variables
	* @return mixed whatever the included file returns, 1 if it doesn't return anything
	*/
	function includeOnce(string $filename) {
		return include_once "./$filename";
	}

	/** Get human readable plugin name, e.g. 'Dump Json' from AdminerDumpJson
	* @param object $plugin
	*/
	static function pluginName($plugin): string {
		return preg_replace('~^ Adminer\\\\? ~', '', preg_replace('~[A-Z]~', ' $0', get_class($plugin)));
	}

	/** Get HTML with plugin description and screenshot link
	* @param object $plugin
	*/
	static function describe($plugin): string {
		$description = (method_exists($plugin, 'description') ? $plugin->description() : "");
		if (!$description) {
			$reflection = new \ReflectionObject($plugin);
			if (preg_match('~^/[\s*]+(.+?)(?:\s*\*/)?$~m', $reflection->getDocComment(), $match)) {
				$description = $match[1];
			}
		}
		$screenshot = (method_exists($plugin, 'screenshot') ? $plugin->screenshot() : "");
		return h($description)
			. ($screenshot ? ($description ? " " : "") . "(<a href='" . h($screenshot) . "'" . target_blank() . ">" . lang(102) . "</a>)" : "")
		;
	}

	/** Get checksum of a plugin or design file, ignoring line ends and translations
	* @return string hex crc32
	*/
	static function checksum(string $filename): string {
		$file = str_replace("\r", "", file_get_contents($filename));
		$file = preg_replace('~\n\tprotected \$translations = array\(.*?\n\t\);~s', '', $file);
		return dechex(crc32($file));
	}

	/** Get checksums of files with loaded plugins
	* @return string[] plugin name in key, hex crc32 in value
	*/
	function checksums(): array {
		$filenames = array_values($this->driverFiles);
		foreach ($this->plugins as $plugin) {
			$reflection = new \ReflectionObject($plugin);
			$filenames[] = $reflection->getFileName();
		}
		$return = array();
		foreach ($filenames as $filename) {
			$return[basename($filename, '.php')] = self::checksum($filename);
		}
		return $return;
	}

	/** Get checksums of official plugins shipped with this Adminer version
	* @return string[] plugin name in key, hex crc32
	*/
	static function officialChecksums(): array {
		return array(
			'adminer.js' => 'a0599090',
			'backward-keys' => '1c017d59',
			'before-unload' => '9674d220',
			'config' => 'bd5d79e5',
			'dark-switcher' => '8c201319',
			'database-hide' => 'e304a899',
			'designs' => 'c0a56b18',
			'donation' => '365aa745',
			'dump-alter' => '896b579e',
			'dump-bz2' => 'c0d6de78',
			'dump-date' => '512aad63',
			'dump-json' => 'f8aa6b99',
			'dump-xml' => 'aedd2d3a',
			'dump-zip' => '96882e78',
			'edit-foreign' => 'd04a0ac8',
			'edit-textarea' => 'a178d7d9',
			'editor-setup' => 'a7dc3a37',
			'editor-views' => '5c12b185',
			'enum-option' => 'e9005cb0',
			'file-upload' => 'c73ea1dd',
			'foreign-system' => '634ce119',
			'frames' => 'b0e1d11a',
			'highlight-codemirror' => 'ada4b569',
			'highlight-monaco' => '95cf93b3',
			'highlight-prism' => '19933b19',
			'import-csv' => 'ecdf0092',
			'login-ip' => '57ce81f5',
			'login-otp' => 'd8ae9ea2',
			'login-passkey' => 'c14ec766',
			'login-password-less' => 'e150daac',
			'login-reverse-proxy' => '24558ea2',
			'login-servers' => '3bf04d85',
			'login-ssl' => 'c49b04dc',
			'login-table' => 'f3b6e8e',
			'menu-links' => '55b9b15c',
			'name-patterns' => '84c10d09',
			'remote-color' => 'c5e74631',
			'row-numbers' => 'aed57871',
			'select-email' => 'c33a2661',
			'select-expression' => 'd743138e',
			'select-foreign' => '2c6bb6c3',
			'select-image' => '19dd2499',
			'slugify' => '7b422f0e',
			'sql-gemini' => 'd65d01df',
			'sql-log' => 'b9aa4ea6',
			'sql-url-length' => 'cd70f1a0',
			'table-indexes-structure' => 'e0b1433',
			'table-structure' => 'f71ec61b',
			'tables-filter' => '2729bf7',
			'timeout' => '9e9bce60',
			'version-github' => '627cadf9',
			'version-noverify' => '966937e9',
			'clickhouse' => 'ef0f7d0b',
			'elastic' => '9bd4f1c8',
			'firebird' => '995f9b7c',
			'igdb' => 'a37ffc74',
			'imap' => 'da516eab',
			'mongo' => 'aedb499d',
			'redis' => 'c9427c8b',
			'simpledb' => '3777af7',
		);
	}

	/**
	* @param literal-string $name
	* @param mixed[] $params
	* @return mixed
	*/
	function __call(string $name, array $params) {
		$args = array();
		foreach ($params as $key => $val) {
			// some plugins accept params by reference - we don't need to propagate it outside, just to the other plugins
			$args[] = &$params[$key];
		}
		$return = null;
		foreach ($this->hooks[$name] as $plugin) {
			$value = call_user_func_array(array($plugin, $name), $args);
			if ($value !== null) {
				if (!self::$append[$name]) { // non-null value from non-appending method short-circuits the other plugins
					return $value;
				}
				$return = $value + (array) $return;
			}
		}
		return $return;
	}
}

?>
<?php
// the overridable methods don't use return type declarations so that plugins can be compatible with PHP 5
abstract class Plugin {
	/** @var bool */ static $optional = false; // true lets users switch the plugin off and on in AdminerConfig, untyped to allow redeclaring in plugins
	/** @var bool @visibility protected(set) */ public $enabled = true; // default state of an optional plugin
	/** @var array<literal-string, string|list<string>>[] */ protected $translations = array(); // key is language code

	/** Disable an optional plugin by default, users can enable it in AdminerConfig
	* @return $this
	*/
	function disable() {
		$this->enabled = false;
		return $this;
	}

	/** Get plain text plugin description; empty string means to use the first line of class doc-comment
	* @return string
	*/
	function description() {
		return $this->lang('');
	}

	/** Get URL of plugin screenshot
	* @return string
	*/
	function screenshot() {
		return "";
	}

	/** Translate a string from $this->translations; Adminer\lang() doesn't work for single language versions
	* @param literal-string $idf
	* @param float|string $number
	*/
	protected function lang(string $idf, $number = null): string {
		$args = func_get_args();
		$args[0] = idx($this->translations[LANG], $idf) ?: $idf;
		return call_user_func_array('Adminer\lang_format', $args);
	}
}

?>
<?php
/** Require a password verified by Adminer
* Instantiate it in adminer-plugins.php, it must not extend Plugin - Plugins would ask to configure it.
*/
class Password {
	private string $password_hash;
	private ?bool $password_matches = null;

	/** @param string $password_hash result of password_hash() */
	function __construct(string $password_hash) {
		$this->password_hash = $password_hash;
	}

	/** Get plain text description printed in the list of plugins */
	function description(): string {
		return lang(103);
	}

	/** @return array{string, string, string} */
	function credentials(): array {
		$password = get_password();
		// the server doesn't know our password so don't send it - unless the server requires a password, it can be even the same one
		return array(SERVER, $_GET["username"], ($this->passwordMatches($password) && !password_required() ? "" : $password));
	}

	/** @return bool|void */
	function login(string $login, #[\SensitiveParameter] string $password) {
		if ($this->passwordMatches($password)) {
			return true; // we have verified the password ourselves
		}
		if (!Driver::$passwords || !password_required()) {
			return false; // the server would accept any password so only ours counts
		}
	}

	/** Check if the password is the one allowed by this class
	* @param string|false|null $password result of get_password()
	*/
	protected function passwordMatches($password): bool {
		if ($this->password_matches === null) {
			// password_verify() is available since PHP 5.5 and slow by design
			$this->password_matches = (function_exists('password_verify') && password_verify(strval($password), $this->password_hash));
		}
		return $this->password_matches;
	}
}
 // can be used by adminer-plugins.php

Adminer::$instance =
	(function_exists('adminer_object') ? adminer_object() :
	(is_dir("adminer-plugins") || file_exists("adminer-plugins.php") ? new Plugins(null) :
	new Adminer
));

// this is matched by compile.php
?>
<?php
SqlDriver::$drivers = array("server" => "MySQL / MariaDB") + SqlDriver::$drivers;

if (!defined('Adminer\DRIVER')) {
	define('Adminer\DRIVER', "server"); // server - backwards compatibility

	// MySQLi supports everything, MySQL doesn't support multiple result sets, PDO_MySQL doesn't support orgtable
	if (extension_loaded("mysqli") && $_GET["ext"] != "pdo") {
		class Db extends \mysqli {
			/** @var ?Db */ static $instance;
			public $extension = "MySQLi", $flavor = '';

			function __construct() {
				parent::init();
			}

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				mysqli_report(MYSQLI_REPORT_OFF); // stays between requests, required since PHP 8.1
				$port = $server["port"];
				$empty = ("$server[host]$port$server[socket]" == ""); // use the settings from php.ini
				$ssl = adminer()->connectSsl();
				$use_ssl = ($ssl && ($ssl['key'] || $ssl['cert'] || $ssl['ca'] || isset($ssl['verify']))); // the array can hold options for other drivers only
				if ($use_ssl) {
					$this->ssl_set($ssl['key'], $ssl['cert'], $ssl['ca'], '', '');
				}
				$return = @$this->real_connect(
					(!$empty ? $server["host"] : ini_get("mysqli.default_host")),
					(!$empty || $username != "" ? $username : ini_get("mysqli.default_user")),
					(!$empty || $username . $password != "" ? $password : ini_get("mysqli.default_pw")),
					null,
					($port != "" ? intval($port) : ini_get("mysqli.default_port")),
					($port != "" ? null : $server["socket"]),
					($use_ssl ? ($ssl['verify'] !== false ? MYSQLI_CLIENT_SSL : 64) : 0) // 64 - MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT available since PHP 5.6.16
				);
				$this->options(MYSQLI_OPT_LOCAL_INFILE, 0);
				return ($return ? '' : $this->error);
			}

			function set_charset($charset) {
				if ($this->send_charset($charset)) {
					return true;
				}
				// the client library may not support utf8mb4
				$this->send_charset('utf8');
				return $this->query("SET NAMES $charset");
			}

			/** Set the client character set by the API which sends SET NAMES */
			private function send_charset(string $charset): bool {
				return adminer()->executeQuery("SET NAMES $charset", function () use ($charset) {
					return parent::set_charset($charset);
				});
			}

			function select_db($database) {
				// the API sends COM_INIT_DB
				return adminer()->executeQuery("USE " . idf_escape($database), function () use ($database) {
					return parent::select_db($database);
				});
			}

			function query($query, int $result_mode = MYSQLI_STORE_RESULT) {
				// Adminer passes bool $unbuffered, true is MYSQLI_USE_RESULT
				return adminer()->executeQuery($query, function () use ($query, $result_mode) {
					return parent::query($query, $result_mode);
				});
			}

			function multi_query($query) {
				return adminer()->executeQuery($query, function () use ($query) {
					return parent::multi_query($query);
				});
			}

			function next_result() {
				return self::more_results() && parent::next_result(); // triggers E_STRICT on PHP < 7.4 otherwise
			}

			function quote(string $string): string {
				return "'" . $this->escape_string($string) . "'";
			}

			function inTransaction(): bool {
				return false; // MySQLi exposes no API for it and this class can't extend SqlDb to inherit the default
			}

			function begin(): bool {
				return (method_exists($this, 'begin_transaction') // available since PHP 5.5
					? adminer()->executeQuery("BEGIN", function () {
						return $this->begin_transaction();
					})
					: !!$this->query("BEGIN")
				);
			}

			function commit($flags = 0, $name = null) {
				// the parameters are ignored, MySQLi accepts them only since PHP 5.5
				return adminer()->executeQuery("COMMIT", function () {
					return parent::commit();
				});
			}

			function rollback($flags = 0, $name = null) {
				return adminer()->executeQuery("ROLLBACK", function () {
					return parent::rollback();
				});
			}
		}

	} elseif (extension_loaded("mysql") && !((ini_bool("sql.safe_mode") || ini_bool("mysql.allow_local_infile")) && extension_loaded("pdo_mysql"))) {
		class Db extends SqlDb {
			/** @var resource */ private $link;

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				if (ini_bool("mysql.allow_local_infile")) {
					return lang(104, "'mysql.allow_local_infile'", "MySQLi", "PDO_MySQL");
				}
				$port = "$server[port]$server[socket]";
				$name = $server["host"] . ($port != "" ? ":$port" : ""); // host:port | host:/tmp/mysql.sock
				$this->link = @mysql_connect(
					($name != "" ? $name : ini_get("mysql.default_host")),
					($name . $username != "" ? $username : ini_get("mysql.default_user")),
					($name . $username . $password != "" ? $password : ini_get("mysql.default_password")),
					true,
					131072 // CLIENT_MULTI_RESULTS for CALL
				);
				if (!$this->link) {
					return mysql_error();
				}
				$this->server_info = mysql_get_server_info($this->link);
				return '';
			}

			/** Set the client character set */
			function set_charset(string $charset): bool {
				return $this->send_charset($charset) || $this->send_charset('utf8'); // the client library may not support utf8mb4
			}

			/** Set the client character set by the API which sends SET NAMES */
			private function send_charset(string $charset): bool {
				return adminer()->executeQuery("SET NAMES $charset", function () use ($charset) {
					return mysql_set_charset($charset, $this->link);
				});
			}

			function quote(string $string): string {
				return "'" . mysql_real_escape_string($string, $this->link) . "'";
			}

			function select_db(string $database) {
				// the API sends COM_INIT_DB
				return adminer()->executeQuery("USE " . idf_escape($database), function () use ($database) {
					return mysql_select_db($database, $this->link);
				});
			}

			function query(string $query, bool $unbuffered = false) {
				$result = adminer()->executeQuery($query, function () use ($query, $unbuffered) {
					return @($unbuffered ? mysql_unbuffered_query($query, $this->link) : mysql_query($query, $this->link)); // @ - mute mysql.trace_mode
				});
				$this->error = "";
				if (!$result) {
					$this->errno = mysql_errno($this->link);
					$this->error = mysql_error($this->link);
					return false;
				}
				if ($result === true) {
					$this->affected_rows = mysql_affected_rows($this->link);
					$this->info = mysql_info($this->link);
					return true;
				}
				return new Result($result);
			}
		}

		class Result {
			public $num_rows; // number of rows in the result
			/** @var resource */ private $result;
			private int $offset = 0;

			/** @param resource $result */
			function __construct($result) {
				$this->result = $result;
				$this->num_rows = mysql_num_rows($result);
			}

			/** Fetch next row as associative array
			* @return array<?string>|false
			*/
			function fetch_assoc() {
				return mysql_fetch_assoc($this->result);
			}

			/** Fetch next row as numbered array
			* @return list<?string>|false
			*/
			function fetch_row() {
				return mysql_fetch_row($this->result);
			}

			/** Fetch next field
			* @return ResultField native_type is the type name used by the database
			*/
			function fetch_field(): \stdClass {
				$return = mysql_fetch_field($this->result, $this->offset++); // offset required under certain conditions
				$return->orgtable = $return->table;
				$return->native_type = idx(array("string" => "varchar", "real" => "double"), $return->type, $return->type); // the other names match the MySQL types
				return $return;
			}
		}

	} elseif (extension_loaded("pdo_mysql")) {
		class Db extends PdoDb {
			public $extension = "PDO_MySQL";

			function attach(array $server, string $username, #[\SensitiveParameter] string $password): string {
				$options = array(\PDO::MYSQL_ATTR_LOCAL_INFILE => false);
				if (isset($_GET["select"])) { // we don't have SqlDb::$untrusted here yet
					$options[1012] = false; // 1012 - PDO::MYSQL_ATTR_MULTI_STATEMENTS available since PHP 5.5.21, can be set only when connecting
				}
				$ssl = adminer()->connectSsl();
				if ($ssl) {
					if ($ssl['key']) {
						$options[\PDO::MYSQL_ATTR_SSL_KEY] = $ssl['key'];
					}
					if ($ssl['cert']) {
						$options[\PDO::MYSQL_ATTR_SSL_CERT] = $ssl['cert'];
					}
					if ($ssl['ca']) {
						$options[\PDO::MYSQL_ATTR_SSL_CA] = $ssl['ca'];
					}
					if (isset($ssl['verify'])) {
						$options[\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = $ssl['verify'];
					}
				}
				$host = $server["host"];
				$port = $server["port"];
				$socket = $server["socket"];
				return $this->dsn(
					"mysql:charset=utf8" . ($host != "" ? ";host=$host" : '') . ($port != "" ? ";port=$port" : ($socket != "" ? ";unix_socket=$socket" : "")),
					$username,
					$password,
					$options
				);
			}

			function set_charset($charset) {
				return $this->query("SET NAMES $charset"); // the DSN sets utf8 accepted by any server, utf8mb4 needs MySQL 5.5.3
			}

			function select_db(string $database) {
				// database selection is separated from the connection so dbname in DSN can't be used
				return $this->query("USE " . idf_escape($database));
			}

			function query(string $query, bool $unbuffered = false) {
				$this->pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, !$unbuffered);
				return parent::query($query, $unbuffered);
			}
		}

	}



	class Driver extends SqlDriver {
		static $extensions = array("MySQLi", "MySQL", "PDO_MySQL");
		static $jush = "sql"; // JUSH identifier

		static $serverSocket = true;

		public $unsigned = array("unsigned", "zerofill", "unsigned zerofill");
		public $functions = array("char_length", "date", "from_unixtime", "lower", "round", "floor", "ceil", "sec_to_time", "time_to_sec", "upper");
		public $grouping = array("avg", "count", "count distinct", "group_concat", "max", "min", "sum");
		public $partitionBy = array("HASH", "LINEAR HASH", "KEY", "LINEAR KEY", "RANGE", "LIST");

		function operators(?array $tableStatus): array {
			return array("=", "<", ">", "<=", ">=", "!=", "&", "LIKE", "LIKE %%", "REGEXP", "IN", "BETWEEN", "FIND_IN_SET", "IS NULL", "NOT LIKE", "NOT REGEXP", "NOT IN", "IS NOT NULL", "SQL");
		}

		static function connect(string $server, string $username, #[\SensitiveParameter] string $password) {
			$connection = parent::connect($server, $username, $password);
			if (is_string($connection)) {
				// windows-1252 - the same as MySQL latin1
				if (function_exists('iconv') && !is_utf8($connection) && strlen($s = iconv("windows-1252", "utf-8//IGNORE", $connection)) > strlen($connection)) {
					$connection = $s;
				}
				return $connection;
			}
			$connection->set_charset(charset($connection));
			$connection->query("SET sql_quote_show_create = 1, autocommit = 1");
			$connection->flavor = (preg_match('~MariaDB~', $connection->server_info) ? 'maria' : 'mysql');
			add_driver(DRIVER, ($connection->flavor == 'maria' ? "MariaDB" : "MySQL"));
			return $connection;
		}

		function __construct(Db $connection) {
			parent::__construct($connection);
			$this->types = array(
				lang(36) => array("tinyint" => 3, "smallint" => 5, "mediumint" => 8, "int" => 10, "bigint" => 20, "decimal" => 66, "float" => 12, "double" => 21),
				lang(37) => array("date" => 10, "datetime" => 19, "timestamp" => 19, "time" => 10, "year" => 4),
				lang(38) => array("char" => 255, "varchar" => 65535, "tinytext" => 255, "text" => 65535, "mediumtext" => 16777215, "longtext" => 4294967295),
				lang(105) => array("enum" => 65535, "set" => 64),
				lang(39) => array("bit" => 20, "binary" => 255, "varbinary" => 65535, "tinyblob" => 255, "blob" => 65535, "mediumblob" => 16777215, "longblob" => 4294967295),
				lang(41) => array("geometry" => 0, "point" => 0, "linestring" => 0, "polygon" => 0, "multipoint" => 0, "multilinestring" => 0, "multipolygon" => 0, "geometrycollection" => 0),
			);
			$this->insertFunctions = array(
				"char" => "md5/sha1/password/encrypt/uuid",
				"binary" => "md5/sha1",
				"date|time" => "now",
			);
			$this->editFunctions = array(
				number_type() => "+/-",
				"date" => "+ interval/- interval",
				"time" => "addtime/subtime",
				"char|text" => "concat",
			);
			if (min_version('5.7.8', 10.2, $connection)) {
				$this->types[lang(38)]["json"] = 4294967295;
			}
			if (min_version('', 10.7, $connection)) {
				$this->types[lang(38)]["uuid"] = 128;
				$this->insertFunctions['uuid'] = 'uuid';
			}
			if (min_version('', 10.5, $connection)) {
				$this->types[lang(40)]["inet6"] = 39;
				if (min_version('', '10.10', $connection)) {
					$this->types[lang(40)]["inet4"] = 15;
				}
			}
			if (min_version(9, 11.7, $connection)) {
				$this->types[lang(36)]["vector"] = 16383;
			}
			if (min_version(5.7, 10.2, $connection)) {
				$this->generated = array("STORED", "VIRTUAL");
			}
		}

		function unconvertFunction(array $field) {
			return (preg_match("~binary~", $field["type"]) ? "<code class='jush-sql'>UNHEX</code>"
				: ($field["type"] == "bit" ? doc_link(array('sql' => 'bit-value-literals.html'), "<code>b''</code>")
				: ($field["type"] == "vector" ? "<code class='jush-sql'>" . ($this->conn->flavor == 'maria' ? "VEC_FromText" : "STRING_TO_VECTOR") . "</code>"
				: (preg_match("~geom|point|linestring|polygon~", $field["type"]) ? "<code class='jush-sql' title='SRID=4326;POINT(1 2)'>" . (min_version(8) ? "ST_" : "") . "GeomFromText</code>"
				: ""))));
		}

		function insert(string $table, array $set) {
			return ($set ? parent::insert($table, $set) : queries("INSERT INTO " . table($table) . " ()\nVALUES ()"));
		}

		function insertUpdate(string $table, array $rows, array $primary) {
			$columns = array_keys(reset($rows));
			$prefix = "INSERT INTO " . table($table) . " (" . implode(", ", $columns) . ") VALUES\n";
			$values = array();
			foreach ($columns as $key) {
				$values[$key] = "$key = VALUES($key)";
			}
			$suffix = "\nON DUPLICATE KEY UPDATE " . implode(", ", $values);
			$values = array();
			$length = 0;
			foreach ($rows as $set) {
				$value = "(" . implode(", ", $set) . ")";
				if ($values && (strlen($prefix) + $length + strlen($value) + strlen($suffix) > 1e6)) { // 1e6 - default max_allowed_packet
					if (!queries($prefix . implode(",\n", $values) . $suffix)) {
						return false;
					}
					$values = array();
					$length = 0;
				}
				$values[] = $value;
				$length += strlen($value) + 2; // 2 - strlen(",\n")
			}
			return queries($prefix . implode(",\n", $values) . $suffix);
		}

		function slowQuery(string $query, int $timeout) {
			if (min_version('5.7.8', '10.1.2')) {
				if ($this->conn->flavor == 'maria') {
					return "SET STATEMENT max_statement_time=$timeout FOR $query";
				} elseif (preg_match('~^(SELECT\b)(.+)~is', $query, $match)) {
					return "$match[1] /*+ MAX_EXECUTION_TIME(" . ($timeout * 1000) . ") */ $match[2]";
				}
			}
		}

		/** Convert column to the value displayed in select
		* @param string $idf escaped column name
		* @param Field $field
		* @return string empty if the value is displayed as it is stored
		*/
		function convertColumn(string $idf, array $field): string {
			if (preg_match("~binary~", $field["type"])) {
				return "HEX($idf)";
			}
			if ($field["type"] == "bit") {
				return "BIN($idf + 0)"; // + 0 is required outside MySQLnd
			}
			if ($field["type"] == "vector") {
				return ($this->conn->flavor == 'maria' ? "VEC_ToText" : "VECTOR_TO_STRING") . "($idf)";
			}
			if (preg_match("~geom|point|linestring|polygon~", $field["type"])) {
				$prefix = (min_version(8) ? "ST_" : "");
				$srid = $prefix . "SRID($idf)";
				return "CONCAT(IF($srid, CONCAT('SRID=', $srid, ';'), ''), $prefix" . "AsWKT($idf))"; // EWKT, WKT doesn't contain SRID
			}
			return "";
		}

		function convertSearch(string $idf, array $val, array $field): string {
			// the searched value is compared with the value displayed in select
			return ($this->convertColumn($idf, $field)
				?: (preg_match('~' . text_type() . '~', $field["type"]) && !preg_match("~^utf8~", $field["collation"]) && preg_match('~[\x80-\xFF]~', $val['val'])
					? "CONVERT($idf USING " . charset($this->conn) . ")"
					: $idf
				)
			);
		}

		function typeName(\stdClass $field): string {
			$name = parent::typeName($field);
			if ($name != "") {
				// PDO_MySQL reports the internal names in upper case, it can't tell text from blob, varchar from varbinary and char from binary
				$types = array(
					"TINY" => "tinyint", "SHORT" => "smallint", "LONG" => "int", "INT24" => "mediumint", "LONGLONG" => "bigint",
					"NEWDECIMAL" => "decimal", "VAR_STRING" => "varchar", "STRING" => "char",
				);
				return idx($types, $name, strtolower($name));
			}
			// MySQLi reports the numbers used in the protocol, https://dev.mysql.com/doc/dev/mysql-server/latest/field__types_8h.html
			$types = array(
				"decimal", "tinyint", "smallint", "int", "float", "double",
				7 => "timestamp", "bigint", "mediumint", "date", "time", "datetime", "year",
				15 => "varchar", "bit",
				242 => "vector",
				245 => "json", "decimal", "enum", "set", "tinytext", "mediumtext", "longtext", "text", "varchar", "char", "geometry",
			);
			$return = idx($types, $field->type, "");
			return ($field->charsetnr == 63 // 63 - binary
				? str_replace(array("text", "varchar", "char"), array("blob", "varbinary", "binary"), $return)
				: $return
			);
		}

		function quoteBinary(string $s): string {
			return "X" . q(bin2hex($s));
		}

		function md5(string $column, array $field) {
			if (is_blob($field) || preg_match('~' . text_type() . '~', $field["type"])) {
				// PHP hashes the value in the connection charset
				return "MD5(" . (is_blob($field) || preg_match("~^utf8~", $field["collation"]) ? $column : "CONVERT($column USING " . charset($this->conn) . ")") . ")";
			}
		}

		function warnings() {
			$result = $this->conn->query("SHOW WARNINGS");
			if ($result && $result->num_rows) {
				ob_start();
				print_select_result($result); // print_select_result() usually needs to print a big table progressively
				return ob_get_clean();
			}
		}

		function errorLine(string $query): int {
			return (preg_match('~ at line (\d+)$~', $this->conn->error, $match) ? (int) $match[1] : 0); // syntax errors end by "near '...' at line 1"
		}

		function tableHelp(string $name, bool $is_view = false) {
			$maria = ($this->conn->flavor == 'maria');
			if (information_schema(DB)) {
				return strtolower(str_replace("_", "-", DB) . "-" . ($maria ? "$name-table/" : str_replace("_", "-", $name) . "-table.html"));
			}
			if (DB == "sys") {
				// x$ views are documented together with the view they are based on
				return ($maria ? "sys-schema/" : strtolower("sys-" . str_replace("_", "-", preg_replace('~^x\$~', '', $name)) . ".html")); //! MariaDB documents each view but the URL is not derivable
			}
			if (DB == "mysql") {
				return ($maria ? "mysql$name-table/" : "system-schema.html"); //! more precise link
			}
		}

		function partitionsInfo(string $table): array {
			$from = "FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA = " . q(DB) . " AND TABLE_NAME = " . q($table);
			$result = $this->conn->query("SELECT PARTITION_METHOD, PARTITION_EXPRESSION, PARTITION_ORDINAL_POSITION $from ORDER BY PARTITION_ORDINAL_POSITION DESC LIMIT 1");
			$row = ($result ? $result->fetch_row() : null);
			if (!$row) { // the table doesn't exist
				return array();
			}
			$return = array();
			list($return["partition_by"], $return["partition"], $return["partitions"]) = $row;
			$partitions = get_key_vals("SELECT PARTITION_NAME, PARTITION_DESCRIPTION $from AND PARTITION_NAME != '' ORDER BY PARTITION_ORDINAL_POSITION");
			$return["partition_names"] = array_keys($partitions);
			$return["partition_values"] = array_values($partitions);
			return $return;
		}

		/** @return string[] */
		function checkConstraints(string $table): array {
			$return = parent::checkConstraints($table);
			return ($this->conn->flavor == 'maria' ? $return : array_map('stripslashes', $return)); // MySQL escapes the clause in information_schema once more than SHOW CREATE TABLE, MariaDB doesn't
		}

		function hasCStyleEscapes(): bool {
			static $c_style;
			if ($c_style === null) {
				$sql_mode = get_val("SHOW VARIABLES LIKE 'sql_mode'", 1, $this->conn);
				$c_style = (strpos($sql_mode, 'NO_BACKSLASH_ESCAPES') === false);
			}
			return $c_style;
		}

		function hasEstimatedRows(): bool {
			return true; // InnoDB
		}

		function isSystem(string $db, string $schema = ""): bool {
			return information_schema($db, $schema) || in_array($db, array("mysql", "sys"));
		}

		function lineComment(): string {
			return "#|-- "; // MySQL requires a space after --
		}

		function engines(): array {
			$return = array();
			foreach (get_rows("SHOW ENGINES") as $row) {
				if (preg_match("~YES|DEFAULT~", $row["Support"])) {
					$return[] = $row["Engine"];
				}
			}
			return $return;
		}

		function indexAlgorithms(array $tableStatus): array {
			return (preg_match('~^(MEMORY|NDB)$~', $tableStatus["Engine"]) ? array("HASH", "BTREE") : array());
		}
	}



	/** Escape database identifier */
	function idf_escape(string $idf): string {
		return "`" . str_replace("`", "``", $idf) . "`";
	}

	/** Get escaped table name */
	function table(string $idf): string {
		return idf_escape($idf);
	}

	/** Get list of databases, cached if getting it is slow
	* @return list<string>
	*/
	function get_databases(bool $flush): array {
		$return = get_session("dbs");
		if ($return === null) {
			$query = "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA ORDER BY SCHEMA_NAME"; // SHOW DATABASES can be disabled by skip_show_database
			$start = microtime(true);
			$return = ($flush ? slow_query($query) : get_vals($query));
			if (microtime(true) - $start > 0.1) { // cache only a slow list, otherwise it would just get stale
				restart_session();
				set_session("dbs", $return);
				stop_session();
			}
		}
		return $return;
	}

	/** Formulate SQL query with limit
	* @param string $query everything after SELECT
	* @param string $where including WHERE
	*/
	function limit(string $query, string $where, int $limit, int $offset = 0, string $separator = " "): string {
		return " $query$where" . ($limit ? $separator . "LIMIT $limit" . ($offset ? " OFFSET $offset" : "") : "");
	}

	/** Formulate SQL modification query with limit 1
	* @param string $query everything after UPDATE or DELETE
	*/
	function limit1(string $table, string $query, string $where, string $separator = "\n"): string {
		return limit($query, $where, 1, 0, $separator);
	}

	/** Get database collation
	* @param string[][] $collations result of collations()
	*/
	function db_collation(string $db, array $collations): ?string {
		static $return; // the database list asks for each database
		if ($return === null) {
			$return = get_key_vals("SELECT SCHEMA_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA");
		}
		return $return[$db];
	}

	/** Get logged user */
	function logged_user(): string {
		return get_val("SELECT CURRENT_USER()"); // the account matched by the connection, it is used in DEFINER if the clause is omitted
	}

	/** Get tables list
	* @return string[] [$name => $type]
	*/
	function tables_list(): array {
		return get_key_vals("SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME");
	}

	/** Count tables in all databases
	* @param list<string> $databases
	* @return int[] [$db => $tables]
	*/
	function count_tables(array $databases): array {
		$return = array();
		foreach ($databases as $db) {
			$return[$db] = count(get_vals("SHOW TABLES IN " . idf_escape($db)));
		}
		return $return;
	}

	/** Get table status
	* @param bool $fast return only "Name", "Engine" and "Comment" fields
	* @return array<string, TableStatus>
	*/
	function table_status(string $name = "", bool $fast = false): array {
		$return = array();
		$query = "SELECT ENGINE AS Engine, TABLE_NAME AS Name, TABLE_COMMENT AS Comment FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() "
			. ($name != "" ? "AND TABLE_NAME = " . q($name) : "ORDER BY Name");
		// the servers return an error instead of the Comment of a table which cannot be opened, MySQL repeats it also in all the following tables
		$schema = array();
		foreach (($fast ? array() : get_rows($query)) as $row) {
			$schema[$row["Name"]] = $row;
		}
		$previous = null;
		foreach (get_rows($fast ? $query : "SHOW TABLE STATUS" . ($name != "" ? " LIKE " . q(addcslashes($name, "%_\\")) : "")) as $row) {
			$original = idx($schema, $row["Name"]);
			if ($original) {
				if ($row["Comment"] !== $original["Comment"] && $row["Comment"] !== $previous) { // an error instead of the comment, the following tables only repeat it
					$row["Error"] = $row["Comment"];
				}
				$previous = $row["Comment"];
				$row["Comment"] = $original["Comment"];
				$row["Engine"] = $original["Engine"]; // MariaDB returns NULL for a table which cannot be opened, unlike information_schema
			}
			if ($row["Engine"] == "InnoDB") {
				// ignore internal comment, unnecessary since MySQL 5.1.21
				$row["Comment"] = preg_replace('~(?:(.+); )?InnoDB free: .*~', '\1', $row["Comment"]);
			}
			if (!isset($row["Engine"])) {
				$row["Comment"] = "";
			}
			if ($name != "") {
				// MariaDB: Table name is returned as lowercase on macOS, so we fix it here.
				$row["Name"] = $name;
			}
			$return[$row["Name"]] = $row;
		}
		return $return;
	}

	/** Find out whether the identifier is view
	* @param TableStatus $table_status
	*/
	function is_view(array $table_status): bool {
		return $table_status["Engine"] === null;
	}

	/** Check if table supports foreign keys
	* @param TableStatus $table_status
	*/
	function fk_support(array $table_status): bool {
		return preg_match('~InnoDB|IBMDB2I' . (min_version(5.6) ? '|NDB' : '') . '~i', $table_status["Engine"]);
	}

	/** Parse type declaration
	* @return array{string, string, string} [type, length, unsigned]
	*/
	function parse_type(string $full_type): array {
		preg_match('~^([^( ]+)(?:\((.+)\))?( unsigned)?( zerofill)?$~', $full_type, $match);
		return array($match[1], $match[2], ltrim($match[3] . $match[4]));
	}

	/** Get information about fields
	* @return Field[]
	*/
	function fields(string $table): array {
		$maria = (connection()->flavor == 'maria');
		$return = array();
		foreach (get_rows("SELECT * FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . q($table) . " ORDER BY ORDINAL_POSITION") as $row) {
			$field = $row["COLUMN_NAME"];
			$type = $row["COLUMN_TYPE"];
			$generation = $row["GENERATION_EXPRESSION"];
			$extra = $row["EXTRA"];
			// https://mariadb.com/kb/en/library/show-columns/, https://github.com/vrana/adminer/pull/359#pullrequestreview-276677186
			preg_match('~^(VIRTUAL|PERSISTENT|STORED)~', $extra, $generated);
			list($type_name, $length, $unsigned) = parse_type($type);
			$default = $row["COLUMN_DEFAULT"];
			$default_sql = false;
			if ($default != "") {
				$quoted = $maria;
				if ($maria) {
					$default_sql = !preg_match("~^('(?:[^'\\\\]|\\\\.|'')*'|NULL|[-+]?[\\d.]+)$~s", $default); // MariaDB quotes strings
				} elseif (preg_match('~text|json~', $type_name) || preg_match('~\bDEFAULT_GENERATED\b~', $extra)) {
					// default value a'b of text column is stored as _utf8mb4\'a\\\'b\' in MySQL, other expressions escape the quotes too
					$default = stripslashes($default);
					$quoted = preg_match("~^(_\\w+)?('(?:[^'\\\\]|\\\\.|'')*')$~s", $default, $match);
					if ($quoted) {
						$default = $match[2];
					} else {
						$default_sql = true;
					}
				} elseif (preg_match("~^[bx]'[\\da-f]*'$~i", $default)) {
					$default_sql = true; // a bit or hex literal can't be quoted
				}
				if ($quoted) {
					$default = ($default == "NULL" ? null : (preg_match("~^'.*'$~s", $default) ? stripslashes(idf_unescape($default)) : $default));
				}
				if (preg_match('~binary~', $type_name) && preg_match("~^(?:0x(\\w*)|x'(\\w*)')$~", $default, $match)) {
					$default = pack("H*", $match[1] . idx($match, 2)); // MySQL reports 0x6162, MariaDB x'6162'
					$default_sql = false;
				}
			}
			$return[$field] = array(
				"field" => $field,
				"full_type" => $type,
				"type" => $type_name,
				"length" => $length,
				"unsigned" => $unsigned,
				"default" => ($generated
					? ($maria ? $generation : stripslashes($generation))
					: $default
				),
				"default_sql" => (!$generated && $default_sql),
				"null" => ($row["IS_NULLABLE"] == "YES"),
				"auto_increment" => ($extra == "auto_increment"),
				// MariaDB reports current_timestamp(), the precision is the length
				"on_update" => (preg_match('~\bon update current_timestamp\b~i', $extra) ? "CURRENT_TIMESTAMP" : ""), //! available since MySQL 5.1.23
				"collation" => $row["COLLATION_NAME"],
				"privileges" => array_flip(explode(",", "$row[PRIVILEGES],where,order")),
				"comment" => $row["COLUMN_COMMENT"],
				"primary" => ($row["COLUMN_KEY"] == "PRI"),
				"generated" => ($generated[1] == "PERSISTENT" ? "STORED" : $generated[1]),
				"srid" => $row["SRS_ID"], // MySQL 8
			);
		}
		return $return;
	}

	/** Get table indexes
	* @return Index[]
	*/
	function indexes(string $table, ?Db $connection2 = null): array {
		$return = array();
		foreach (get_rows("SHOW INDEX FROM " . table($table), $connection2) as $row) {
			$name = $row["Key_name"];
			$return[$name]["type"] = ($name == "PRIMARY" ? "PRIMARY"
				: ($row["Index_type"] == "FULLTEXT" ? "FULLTEXT"
				: ($row["Non_unique"] ? (preg_match('~^(SPATIAL|VECTOR)$~', $row["Index_type"]) ? $row["Index_type"] : "INDEX")
				: "UNIQUE")));
			$return[$name]["columns"][] = $row["Column_name"];
			$return[$name]["lengths"][] = ($row["Index_type"] == "SPATIAL" ? null : $row["Sub_part"]);
			$return[$name]["descs"][] = null;
			$return[$name]["algorithm"] = $row["Index_type"];
		}
		return $return;
	}

	/** Get foreign keys in table
	* @return ForeignKey[]
	*/
	function foreign_keys(string $table): array {
		static $pattern = '(?:`(?:[^`]|``)+`|"(?:[^"]|"")+")';
		$return = array();
		$create_table = get_val("SHOW CREATE TABLE " . table($table), 1);
		if ($create_table) {
			preg_match_all(
				"~CONSTRAINT ($pattern) FOREIGN KEY ?\\(((?:$pattern,? ?)+)\\) REFERENCES ($pattern)(?:\\.($pattern))? \\(((?:$pattern,? ?)+)\\)(?: ON DELETE ("
					. driver()->onActions . "))?(?: ON UPDATE (" . driver()->onActions . "))?~",
				$create_table,
				$matches,
				PREG_SET_ORDER
			);
			foreach ($matches as $match) {
				preg_match_all("~$pattern~", $match[2], $source);
				preg_match_all("~$pattern~", $match[5], $target);
				$return[idf_unescape($match[1])] = array(
					"db" => idf_unescape($match[4] != "" ? $match[3] : $match[4]),
					"table" => idf_unescape($match[4] != "" ? $match[4] : $match[3]),
					"source" => array_map('Adminer\idf_unescape', $source[0]),
					"target" => array_map('Adminer\idf_unescape', $target[0]),
					"on_delete" => ($match[6] ?: "RESTRICT"),
					"on_update" => ($match[7] ?: "RESTRICT"),
				);
			}
		}
		return $return;
	}

	/** Get view SELECT
	* @return array{select:string}
	*/
	function view(string $name): array {
		return array("select" => preg_replace('~^(?:[^`]|`[^`]*`)*\s+AS\s+~isU', '', get_val("SHOW CREATE VIEW " . table($name), 1)));
	}

	/** Get sorted grouped list of collations
	* @return string[][]
	*/
	function collations(): array {
		$return = array();
		foreach (get_rows("SHOW COLLATION") as $row) {
			$return[$row["Charset"]][] = $row["Collation"];
		}
		ksort($return);
		foreach ($return as $key => $val) {
			sort($return[$key]);
		}
		return $return;
	}

	/** Find out if the database or schema is a read-only system catalog */
	function information_schema(string $db, string $schema = ""): bool {
		return ($db == "information_schema")
			|| (min_version(5.5) && $db == "performance_schema");
	}

	/** Get escaped error message */
	function error(): string {
		return h(preg_replace('~^You have an error.*syntax to use~U', "Syntax error", connection()->error));
	}

	/** Create database
	* @return Result
	*/
	function create_database(string $db, string $collation) {
		return queries("CREATE DATABASE " . idf_escape($db) . ($collation ? " COLLATE " . q($collation) : ""));
	}

	/** Drop databases
	* @param list<string> $databases
	*/
	function drop_databases(array $databases): bool {
		$return = apply_queries("DROP DATABASE", $databases, 'Adminer\idf_escape');
		restart_session();
		set_session("dbs", null);
		return $return;
	}

	/** Rename database from DB
	* @param string $name new name
	*/
	function rename_database(string $name, string $collation): bool {
		$return = false;
		if (create_database($name, $collation)) {
			$tables = array();
			$views = array();
			foreach (tables_list() as $table => $type) {
				if ($type == 'VIEW') {
					$views[] = $table;
				} else {
					$tables[] = $table;
				}
			}
			$return = (!$tables && !$views) || move_tables($tables, $views, $name);
			drop_databases($return ? array(DB) : array());
		}
		return $return;
	}

	/** Generate modifier for auto increment column */
	function auto_increment(): string {
		$auto_increment_index = " PRIMARY KEY";
		// don't overwrite primary key by auto_increment
		if ($_GET["create"] != "" && $_POST["auto_increment_col"]) {
			foreach (indexes($_GET["create"]) as $index) {
				if (in_array($_POST["fields"][$_POST["auto_increment_col"]]["orig"], $index["columns"], true)) {
					$auto_increment_index = "";
					break;
				}
				if ($index["type"] == "PRIMARY") {
					$auto_increment_index = " UNIQUE";
				}
			}
		}
		return " AUTO_INCREMENT$auto_increment_index";
	}

	/** Run commands to create or alter table
	* @param string $table "" to create
	* @param string $name new name
	* @param list<array{string, list<string>, string}> $fields of [$orig, $process_field, $after]
	* @param string[] $foreign
	* @param numeric-string|'' $auto_increment
	* @param ?Partitions $partitioning null means remove partitioning
	* @return Result|bool
	*/
	function alter_table(string $table, string $name, array $fields, array $foreign, ?string $comment, string $engine, string $collation, string $auto_increment, ?array $partitioning) {
		$alter = array();
		foreach ($fields as $field) {
			if ($field[1]) {
				$default = $field[1][3];
				if (preg_match('~ GENERATED~', $default)) {
					// swap default and null
					$field[1][3] = (connection()->flavor == 'maria' ? "" : $field[1][2]); // MariaDB doesn't support NULL on virtual columns
					$field[1][2] = $default;
				}
				$alter[] = ($table != "" ? ($field[0] != "" ? "CHANGE " . idf_escape($field[0]) : "ADD") : " ") . " " . implode($field[1]) . ($table != "" ? $field[2] : "");
			} else {
				$alter[] = "DROP " . idf_escape($field[0]);
			}
		}
		$alter = array_merge($alter, $foreign);
		$status = ($comment !== null ? " COMMENT=" . q($comment) : "")
			. ($engine ? " ENGINE=" . q($engine) : "")
			. ($collation ? " COLLATE " . q($collation) : "")
			. ($auto_increment != "" ? " AUTO_INCREMENT=$auto_increment" : "")
		;

		if ($partitioning) {
			$partitions = array();
			if ($partitioning["partition_by"] == 'RANGE' || $partitioning["partition_by"] == 'LIST') {
				foreach ($partitioning["partition_names"] as $key => $val) {
					$value = $partitioning["partition_values"][$key];
					//! SQL injection
					$partitions[] = "\n  PARTITION " . idf_escape($val) . " VALUES " . ($partitioning["partition_by"] == 'RANGE' ? "LESS THAN" : "IN") . ($value != "" ? " ($value)" : " MAXVALUE");
				}
			}
			// $partitioning["partition"] can be expression, not only column
			$status .= "\nPARTITION BY $partitioning[partition_by]($partitioning[partition])";
			if ($partitions) {
				$status .= " (" . implode(",", $partitions) . "\n)";
			} elseif ($partitioning["partitions"]) {
				$status .= " PARTITIONS " . (+$partitioning["partitions"]);
			}
		} elseif ($partitioning === null) {
			$status .= "\nREMOVE PARTITIONING";
		}

		if ($table == "") {
			return queries("CREATE TABLE " . table($name) . " (\n" . implode(",\n", $alter) . "\n)$status");
		}
		if ($table != $name) {
			$alter[] = "RENAME TO " . table($name);
		}
		if ($status) {
			$alter[] = ltrim($status);
		}
		return ($alter ? queries("ALTER TABLE " . table($table) . "\n" . implode(",\n", $alter)) : true);
	}

	/** Run commands to alter indexes
	* @param string $table escaped table name
	* @param list<array{string, string, 'DROP'|list<string>, 3?: string, 4?: string}> $alter
	*	of ["index type", "name", ["column definition", ...], "algorithm", "condition"] or ["index type", "name", "DROP"]
	* @return Result|bool
	*/
	function alter_indexes(string $table, $alter) {
		$changes = array();
		foreach ($alter as $val) {
			$changes[] = ($val[2] == "DROP"
				? "\nDROP INDEX " . idf_escape($val[1])
				: "\nADD $val[0] " . ($val[0] == "PRIMARY" ? "KEY " : "") . ($val[1] != "" ? idf_escape($val[1]) . " " : "") . "(" . implode(", ", $val[2]) . ")"
			);
		}
		return queries("ALTER TABLE " . table($table) . implode(",", $changes));
	}

	/** Run commands to truncate tables
	* @param list<string> $tables
	*/
	function truncate_tables(array $tables): bool {
		return apply_queries("TRUNCATE TABLE", $tables);
	}

	/** Drop views
	* @param list<string> $views
	* @return Result|bool
	*/
	function drop_views(array $views) {
		return queries("DROP VIEW " . implode(", ", array_map('Adminer\table', $views)));
	}

	/** Drop tables
	* @param list<string> $tables
	* @return Result|bool
	*/
	function drop_tables(array $tables) {
		return queries("DROP TABLE " . implode(", ", array_map('Adminer\table', $tables)));
	}

	/** Move tables to other schema
	* @param list<string> $tables
	* @param list<string> $views
	*/
	function move_tables(array $tables, array $views, string $target): bool {
		$rename = array();
		foreach ($tables as $table) {
			$rename[] = table($table) . " TO " . idf_escape($target) . "." . table($table);
		}
		if (!$rename || queries("RENAME TABLE " . implode(", ", $rename))) {
			$definitions = array();
			foreach ($views as $table) {
				$definitions[table($table)] = view($table);
			}
			connection()->select_db($target);
			$db = idf_escape(DB);
			foreach ($definitions as $name => $view) {
				if (!queries("CREATE VIEW $name AS " . str_replace(" $db.", " ", $view["select"])) || !queries("DROP VIEW $db.$name")) {
					return false;
				}
			}
			return true;
		}
		//! move triggers
		return false;
	}

	/** Copy tables to other schema
	* @param list<string> $tables
	* @param list<string> $views
	*/
	function copy_tables(array $tables, array $views, string $target): bool {
		queries("SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
		foreach ($tables as $table) {
			$name = ($target == DB ? table("copy_$table") : idf_escape($target) . "." . table($table));
			if (
				($_POST["overwrite"] && !queries("\nDROP TABLE IF EXISTS $name"))
				|| !queries("CREATE TABLE $name LIKE " . table($table))
				|| !queries("INSERT INTO $name SELECT * FROM " . table($table))
			) {
				return false;
			}
			foreach (get_rows("SHOW TRIGGERS LIKE " . q(addcslashes($table, "%_\\"))) as $row) {
				$trigger = $row["Trigger"];
				list($event, $of) = trigger_event($row);
				if (
					!queries("CREATE TRIGGER " . ($target == DB ? idf_escape("copy_$trigger") : idf_escape($target) . "." . idf_escape($trigger))
						. " $row[Timing] $event" . ($of != "" ? " $of" : "") . " ON $name FOR EACH ROW\n$row[Statement];")
				) {
					return false;
				}
			}
		}
		foreach ($views as $table) {
			$name = ($target == DB ? table("copy_$table") : idf_escape($target) . "." . table($table));
			$view = view($table);
			if (
				($_POST["overwrite"] && !queries("DROP VIEW IF EXISTS $name"))
				|| !queries("CREATE VIEW $name AS $view[select]") //! USE to avoid db.table
			) {
				return false;
			}
		}
		return true;
	}

	/** Get the trigger events in the Adminer format
	* @param string[] $row row of SHOW TRIGGERS
	* @return array{string, string} [events, columns of UPDATE OF]
	*/
	function trigger_event(array $row): array {
		$events = explode(",", $row["Event"]); // MariaDB 12 returns a comma separated list
		$return = array();
		foreach (array("DELETE", "INSERT", "UPDATE") as $event) { // UPDATE is the last one, only it can be followed by OF
			if (in_array($event, $events)) {
				$return[] = $event;
			}
		}
		$return = implode(" OR ", $return);
		// SHOW TRIGGERS doesn't return the columns of UPDATE OF, SHOW CREATE TRIGGER returns the original statement
		if (
			in_array("UPDATE", $events) && min_version('', '12.0.1')
			&& preg_match('~\s(?:BEFORE|AFTER)\s+(.+?)\s+ON\s~is', get_val("SHOW CREATE TRIGGER " . idf_escape($row["Trigger"]), 2), $match)
			&& preg_match('~\bOF\s+(.+)~is', $match[1], $of)
		) {
			return array("$return OF", $of[1]);
		}
		return array($return, "");
	}

	/** Get information about trigger
	* @param string $name trigger name
	* @return Trigger empty if the trigger doesn't exist
	*/
	function trigger(string $name, string $table): array {
		if ($name == "") {
			return array();
		}
		$rows = get_rows("SHOW TRIGGERS WHERE `Trigger` = " . q($name));
		$return = reset($rows);
		if ($return) {
			list($return["Event"], $return["Of"]) = trigger_event($return);
		}
		return ($return ?: array());
	}

	/** Get defined triggers
	* @return array{0: string, 1: string, 2?: array{ns: string, function: string, name: string}}[] [$timing, $event, $routine]
	*/
	function triggers(string $table): array {
		$return = array();
		foreach (get_rows("SHOW TRIGGERS LIKE " . q(addcslashes($table, "%_\\"))) as $row) {
			list($event) = trigger_event($row);
			$return[$row["Trigger"]] = array($row["Timing"], $event);
		}
		return $return;
	}

	/** Get trigger options
	* @return array{Timing: list<string>, Event: list<string>, Type: list<string>}
	*/
	function trigger_options(): array {
		return array(
			"Timing" => array("BEFORE", "AFTER"),
			"Event" => (min_version('', '12.0.1')
				? array(
					"INSERT", "UPDATE", "UPDATE OF", "DELETE",
					"INSERT OR UPDATE", "INSERT OR UPDATE OF", "DELETE OR INSERT", "DELETE OR UPDATE", "DELETE OR UPDATE OF",
					"DELETE OR INSERT OR UPDATE", "DELETE OR INSERT OR UPDATE OF",
				)
				: array("INSERT", "UPDATE", "DELETE")
			),
			"Type" => array("FOR EACH ROW"),
		);
	}

	/** Get information about stored routine
	* @param 'FUNCTION'|'PROCEDURE' $type
	* @return Routine|array{} empty if the routine doesn't exist
	*/
	function routine(string $name, string $type): array {
		$rows = get_rows("SELECT PARAMETER_NAME, DTD_IDENTIFIER, PARAMETER_MODE, COLLATION_NAME" . (support("routine_default") ? ", PARAMETER_DEFAULT" : "") . "
FROM information_schema.PARAMETERS
WHERE SPECIFIC_SCHEMA = DATABASE() AND ROUTINE_TYPE = '$type' AND SPECIFIC_NAME = " . q($name) . "
ORDER BY ORDINAL_POSITION");
		$fields = array();
		foreach ($rows as $row) {
			$full_type = $row["DTD_IDENTIFIER"];
			list($type_name, $length, $unsigned) = parse_type($full_type);
			$fields[] = array(
				"field" => $row["PARAMETER_NAME"],
				"type" => $type_name,
				"length" => $length,
				"unsigned" => $unsigned,
				"null" => true,
				"full_type" => $full_type,
				"inout" => ($type == "FUNCTION" ? "" : $row["PARAMETER_MODE"]), // FUNCTION parameters are always IN
				"collation" => $row["COLLATION_NAME"],
				"default" => $row["PARAMETER_DEFAULT"],
			);
		}
		$return = connection()->query("SELECT
	ROUTINE_COMMENT comment,
	ROUTINE_DEFINITION definition,
	LOWER(EXTERNAL_LANGUAGE) language,
	IF(DEFINER = CURRENT_USER(), '', DEFINER) definer,
	IF(IS_DETERMINISTIC = 'YES', 'DETERMINISTIC', 'NOT DETERMINISTIC') is_deterministic,
	SQL_DATA_ACCESS data_access,
	CONCAT('SQL SECURITY ', SECURITY_TYPE) security
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = '$type' AND ROUTINE_NAME = " . q($name))->fetch_assoc(); // the aliases must not be reserved words, e.g. DETERMINISTIC is
		if (!$return) {
			return array();
		}
		// ROUTINE_DEFINITION has the string literals unescaped ('\\' becomes '\'), SHOW CREATE has the original body starting on a new line
		if ($return['language'] != 'javascript' && preg_match('~^[^\'"]+(?=[\'"])~', $return['definition'], $match)) {
			$create = get_val("SHOW CREATE $type " . idf_escape($name), 2);
			$pos = strpos($create, "\n$match[0]");
			if ($pos) {
				$return['definition'] = substr($create, $pos + 1);
			}
		}
		$return['options'] = array(
			"DEFINER" => $return['definer'], // empty for the logged user so that the routine can be created by anyone
			"DETERMINISTIC" => $return['is_deterministic'],
			"SQL_DATA_ACCESS" => $return['data_access'],
			"SQL_SECURITY" => $return['security'],
			"COMMENT" => $return['comment'],
		);
		if ($fields && $fields[0]['field'] == '') {
			$return['returns'] = array_shift($fields);
		}
		$return['fields'] = $fields;
		/** @phpstan-var Routine */
		return $return;
	}

	/** Get list of routines
	* @return list<string[]> ["SPECIFIC_NAME" => , "ROUTINE_NAME" => , "ROUTINE_TYPE" => , "DTD_IDENTIFIER" => ]
	*/
	function routines(): array {
		return get_rows("SELECT SPECIFIC_NAME, ROUTINE_NAME, ROUTINE_TYPE, DTD_IDENTIFIER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()");
	}

	/** Get available routine languages
	* @return string[] language => syntax highlighting language of the definition
	*/
	function routine_languages(): array {
		return (min_version(9, 99) // JavaScript requires the MLE component available in MySQL Enterprise Edition and HeatWave, there's no way to detect it
			? array("sql" => "sql", "javascript" => "js") // js - the module is not shipped so the definition stays unhighlighted
			: array() // "SQL" is not required
		);
	}

	/** Get available routine characteristics
	* @param 'FUNCTION'|'PROCEDURE' $routine
	* @return array<string, list<string>> SQL keyword => allowed clauses, the first one is the default; an empty list means a free text
	*/
	function routine_options(string $routine): array {
		return array(
			"DEFINER" => array(),
			"DETERMINISTIC" => array("NOT DETERMINISTIC", "DETERMINISTIC"),
			"SQL_DATA_ACCESS" => array("CONTAINS SQL", "NO SQL", "READS SQL DATA", "MODIFIES SQL DATA"),
			"SQL_SECURITY" => array("SQL SECURITY DEFINER", "SQL SECURITY INVOKER"),
			"COMMENT" => array(),
		);
	}

	/** Get routine signature
	* @param Routine $row
	*/
	function routine_id(string $name, array $row): string {
		return idf_escape($name);
	}

	/** Get last auto increment ID
	* @param Result|bool $result
	*/
	function last_id($result): string {
		return get_val("SELECT LAST_INSERT_ID()"); // mysql_insert_id() truncates bigint
	}

	/** Explain select
	* @return Result
	*/
	function explain(Db $connection, string $query) {
		return $connection->query("EXPLAIN " . (min_version(5.7) ? "" : "PARTITIONS ") . $query);
	}

	/** Get approximate number of rows
	* @param TableStatus $table_status
	* @param list<string> $where
	* @return numeric-string|null null if approximate number can't be retrieved
	*/
	function found_rows(array $table_status, array $where) {
		return ($where || $table_status["Engine"] != "InnoDB" ? null : $table_status["Rows"]);
	}

	/** Get SQL command to create table */
	function create_sql(string $table, ?bool $auto_increment, string $style): string {
		$return = get_val("SHOW CREATE TABLE " . table($table), 1);
		// lower_case_table_names=1 lowercases the name here, the other statements in the export use $table
		$return = preg_replace('~(?<=^CREATE TABLE )`(?:[^`]|``)+`~', addcslashes(table($table), '\\$'), $return);
		if (!$auto_increment) {
			$return = preg_replace('~(\n\)[^\n]*?) AUTO_INCREMENT=\d+~', '\1', $return); // \n) - the table options, not a comment
		}
		return $return;
	}

	/** Get SQL command to truncate table */
	function truncate_sql(string $table): string {
		return "TRUNCATE " . table($table);
	}

	/** Get SQL command to change database */
	function use_sql(string $database, string $style = ""): string {
		$name = idf_escape($database);
		$return = "";
		if (preg_match('~CREATE~', $style) && ($create = get_val("SHOW CREATE DATABASE $name", 1))) {
			set_utf8mb4($create);
			if ($style == "DROP+CREATE") {
				$return = "DROP DATABASE IF EXISTS $name;\n";
			}
			$return .= "$create;\n";
		}
		return $return . "USE $name";
	}

	/** Get SQL commands to create triggers */
	function trigger_sql(string $table): string {
		$return = "";
		foreach (get_rows("SHOW TRIGGERS LIKE " . q(addcslashes($table, "%_\\")), null, "-- ") as $row) {
			list($row["Event"], $row["Of"]) = trigger_event($row);
			$return .= "\n" . create_trigger(" ON " . table($row["Table"]), $row + array("Type" => "FOR EACH ROW")) . ";\n"; // the second ; is the delimiter
		}
		return $return;
	}

	/** Get server variables
	* @return list<string[]> [[$name, $value]]
	*/
	function show_variables(): array {
		return get_rows("SHOW VARIABLES");
	}

	/** Get status variables
	* @return list<string[]> [[$name, $value]]
	*/
	function show_status(): array {
		return get_rows("SHOW STATUS");
	}

	/** Get process list
	* @return list<string[]> [$row]
	*/
	function process_list(): array {
		return get_rows("SHOW FULL PROCESSLIST");
	}

	/** Convert field in select and edit
	* @param Field $field
	* @return string empty if the value is displayed as it is stored
	*/
	function convert_field(array $field): string {
		return driver()->convertColumn(idf_escape($field["field"]), $field);
	}

	/** Convert value in edit after applying functions back
	* @param Field $field
	* @param string $return SQL expression
	*/
	function unconvert_field(array $field, string $return): string {
		if (preg_match("~binary~", $field["type"])) {
			$return = "UNHEX($return)";
		}
		if ($field["type"] == "bit") {
			$return = "CONVERT(b$return, UNSIGNED)";
		}
		if ($field["type"] == "vector") {
			$return = (connection()->flavor == 'maria' ? "VEC_FromText" : "STRING_TO_VECTOR") . "($return)";
		}
		if (preg_match("~geom|point|linestring|polygon~", $field["type"])) {
			$srid = +$field["srid"]; // the stored value can't be used because the column is empty in INSERT
			if (preg_match("~^'SRID=(\\d+);(.*)~is", $return, $match)) {
				$srid = $match[1];
				$return = "'$match[2]";
			}
			$return = (min_version(8) ? "ST_" : "") . "GeomFromText($return, $srid)";
		}
		return $return;
	}

	/** Check whether a feature is supported, the features are listed in docs/developing.md#driver-capabilities
	* @param literal-string $feature
	*/
	function support(string $feature): bool {
		return preg_match(
			'~^(comment|columns|copy|database|drop_col|dump|event|indexes|kill|privileges|move_col|procedure|processlist|routine|sql|status|table|trigger|variables|view'
				. (min_version(8) ? '|descidx' : '')
				. (min_version('8.0.16', '10.2.1') ? '|check' : '')
				. (min_version(8, 99) ? '|fast_status' : '') // MySQL 8 reads table stats from the data dictionary; MariaDB still opens all tables
				. (min_version(99, '11.8') ? '|routine_default' : '')
				. ')$~',
			$feature
		);
	}

	/** Kill a process
	* @param numeric-string $id
	* @return Result|bool
	*/
	function kill_process(string $id) {
		return queries("KILL " . number($id));
	}

	/** Get maximum number of connections
	* @return numeric-string
	*/
	function max_connections(): string {
		return get_val("SELECT @@max_connections");
	}

	// Not used is MySQL but checked in compile.php:

	/** Get user defined types
	* @param bool $extensions include types created by extensions
	* @return string[] [$id => $name]
	*/
	function types(bool $extensions = false): array {
		return array();
	}

	/** Get values of user defined type */
	function type_values(int $id): string {
		return "";
	}

	/** Get definition of user defined type
	* @param int $id type ID
	* @return array{kind:string, definition:string}
	*/
	function type_definition(int $id): array {
		// kind is 'b' base, 'c' composite, 'd' domain, 'e' enum, 'r' range
		// definition is the part of CREATE TYPE or CREATE DOMAIN after the name, empty if the type can't be expressed
		return array("kind" => "", "definition" => "");
	}

	/** Get existing schemas
	* @return list<string>
	*/
	function schemas(): array {
		return array();
	}

	/** Get current schema */
	function get_schema(): string {
		return "";
	}

	/** Set current schema
	* @phpstan-impure other drivers have side effects
	*/
	function set_schema(string $schema, ?Db $connection2 = null): bool {
		return true;
	}

	/** Get comment of a schema */
	function schema_comment(string $schema): string {
		return "";
	}

	/** Set comment of a schema, empty to remove it */
	function set_schema_comment(string $schema, string $comment): bool {
		return true;
	}
}
 // must be included as last driver

define('Adminer\JUSH', Driver::$jush);
define('Adminer\SERVER', "" . $_GET[DRIVER]); // read from pgsql=localhost, '' means default server
define('Adminer\DB', "$_GET[db]"); // for the sake of speed and size
define(
	'Adminer\ME',
	preg_replace('~\?.*~', '', relative_uri()) . '?'
		. (sid() ? SID . '&' : '')
		. ($_GET["ext"] ? "ext=" . url_escape($_GET["ext"]) . '&' : '')
		. (isset($_GET[DRIVER]) ? DRIVER . "=" . url_escape(SERVER) . '&' : '') // no parameter means the default driver at the default server
		. (isset($_GET["username"]) ? "username=" . url_escape($_GET["username"]) . '&' : '')
		// an empty db= means the list of databases in a driver with a single database, the same way as an empty ns= means the database overview
		. (isset($_GET["db"]) ? 'db=' . url_escape(DB) . '&' . (isset($_GET["ns"]) ? "ns=" . url_escape($_GET["ns"]) . "&" : "") : '')
);

if (isset($_GET["manifest"])) {
	?>
<?php
// served before the authentication because the manifest is fetched without connecting to a database
header("Content-Type: application/manifest+json; charset=utf-8");
header("Cache-Control: no-cache"); // the manifest depends on the host and the language
echo json_encode(adminer()->manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
exit;

}

?>
<?php
/** Print HTML header
* @param string $title used in title, breadcrumb and heading, should be HTML escaped
* @param mixed $breadcrumb ["key" => "link", "key2" => ["link", "desc"]], "#section" of the database page, null for nothing, false for driver only, true for driver and server
* @param string $title2 used after colon in title and heading, should be HTML escaped
* @param bool|string $not_found the object in the URL doesn't exist - print only the error and finish the page, a string is passed to page_footer()
* @param string $doc HTML code of doc_link()
*/
function page_header(string $title, string $error = "", $breadcrumb = array(), string $title2 = "", $not_found = false, string $doc = ""): void {
	if ($not_found) {
		header("HTTP/1.1 404 Not Found");
		$error = ($error ?: lang(106)); // the error of the driver is more specific
	}
	page_headers();
	if (is_ajax() && $error) {
		page_messages($error);
		exit;
	}
	if (!ob_get_level()) {
		ob_start('ob_gzhandler', 4096);
	}
	$title_all = $title . ($title2 != "" ? ": $title2" : "");
	$title_page = strip_tags($title_all . (SERVER != "" && SERVER != "localhost" ? h(" - " . SERVER) : "") . " - " . adminer()->name());
	// initial-scale=1 is the default but Chrome 134 on iOS is not able to zoom out without it
	?>
<!DOCTYPE html>
<html lang='<?php echo LANG; ?>' dir='<?php echo lang(107); ?>' class='<?php echo lang(107); ?> nojs'>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
<meta name="robots" content="noindex">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $title_page; ?></title>
<link rel="stylesheet" href="<?php echo h(preg_replace("~\\?.*~", "", ME) . "?file=default.css&version=6.3.3+dc69754c"); ?>">
<?php

	$css = adminer()->css();
	if (is_int(key($css))) { // legacy return value
		$css = array_fill_keys($css, 'light');
	}
	$has_light = in_array('light', $css) || in_array('', $css);
	$has_dark = in_array('dark', $css) || in_array('', $css);
	$dark = ($has_light
		? ($has_dark ? null : false) // both styles - autoswitching, only adminer.css - light
		: ($has_dark ?: null) // only adminer-dark.css - dark, neither - autoswitching
	);
	$media = " media='(prefers-color-scheme: dark)'";
	if ($dark !== false) {
		echo "<link rel='stylesheet'" . ($dark ? "" : $media) . " href='" . h(preg_replace("~\\?.*~", "", ME) . "?file=dark.css&version=6.3.3+dc69754c") . "'>\n";
	}
	echo "<meta name='color-scheme' content='" . ($dark === null ? "light dark" : ($dark ? "dark" : "light")) . "'>\n";

	echo script_src(preg_replace("~\\?.*~", "", ME) . "?file=functions.js&version=6.3.3+dc69754c");
	if (adminer()->head($dark)) {
		echo "<link rel='icon' href='data:image/gif;base64,"
			. "R0lGODlhEAAQAJEAAAQCBPz+/PwCBAROZCH5BAEAAAAALAAAAAAQABAAAAI2hI+pGO1rmghihiUdvUBnZ3XBQA7f05mOak1RWXrNq5nQWHMKvuoJ37BhVEEfYxQzHjWQ5qIAADs='>\n";
		echo "<link rel='apple-touch-icon' href='" . h(preg_replace("~\\?.*~", "", ME) . "?file=logo.svg&version=6.3.3+dc69754c") . "'>\n";
	}
	if (adminer()->manifest()) {
		// crossorigin sends the cookies so that the manifest is in the selected language, the URL is without parameters to be the same on all pages
		echo "<link rel='manifest' href='" . h(preg_replace('~\?.*~', '', ME) . "?manifest=") . "' crossorigin='use-credentials'>\n";
	}
	foreach ($css as $url => $mode) {
		$attrs = ($mode == 'dark' && !$dark
			? $media
			: ($mode == 'light' && $has_dark ? " media='(prefers-color-scheme: light)'" : "")
		);
		echo "<link rel='stylesheet'$attrs href='" . h($url) . "'>\n";
	}
	echo "\n<body class='";
	adminer()->bodyClass();
	echo "'>\n";
	// the event handlers and the <html> classes are registered by functions.js
	echo script((isset($_COOKIE["adminer_version"]) || !adminer()->verifyVersion() ? "" : "onload = partial(verifyVersion, '" . VERSION . "');\n") . "
const offlineMessage = '" . js_escape(lang(108)) . "';
const numberFormat = '" . js_escape(lang(6)) . "';
const numberDigits = '" . js_escape(lang(7)) . "';
const urlSeparators = '" . js_escape(ini_get("arg_separator.input")) . "';");
	echo "<div id='help' class='jush-" . JUSH . " jsonly hidden'" . on('mouseover', 'helpKeep') . on('mouseout', 'helpMouseout') . "></div>\n";
	// #breadcrumb is inside #content for the skins, aria-owns moves it with the form of its search box in front of the main landmark for screen readers
	echo ($breadcrumb !== null ? "<div aria-owns='breadcrumb jump-form'></div>\n" : "");
	echo "<div id='content' role='main'>\n";
	echo "<span id='menuopen' class='jsonly'" . on('click', 'menuToggle') . "><button title='" . lang(109) . "' class='icon icon-move' aria-expanded='false'></button></span>\n";
	if ($breadcrumb !== null) {
		$jump = (class_exists('Adminer\Db') && connection()); // not on the page reporting a missing extension
		$link = substr(preg_replace('~\b(username|db|ns)=[^&]*&~', '', ME), 0, -1);
		echo '<p id="breadcrumb" role="navigation">' . ($jump ? jump_input() : '') . '<a href="' . h($link ?: ".") . '">' . get_driver(DRIVER) . '</a> » ';
		$link = substr(preg_replace('~&(db|ns)=[^&]*~', '', ME), 0, -1);
		$server = adminer()->serverName(SERVER);
		$server = ($server != "" ? $server : lang(48));
		if ($breadcrumb === false) {
			echo "$server\n";
		} else {
			echo "<a href='" . h($link . (DB != "" && support("single_db") ? "&db=" : "")) . "' accesskey='1' title='Alt+Shift+1'>$server</a> » ";
			$section = "";
			if (is_string($breadcrumb)) {
				$section = $breadcrumb;
				$breadcrumb = array();
			}
			if ($_GET["ns"] != "" || (DB != "" && is_array($breadcrumb))) {
				$db_link = "$link&db=" . url_escape(DB) . (support("scheme") ? "&ns=" : "") . (support("single_table") ? "&select=" : "");
				echo '<a href="' . h($db_link . ($_GET["ns"] == "" ? $section : "")) . '">' . h(DB) . '</a> » '; // with ns, the database link leads to the list of schemas
			}
			if (is_array($breadcrumb)) {
				if ($_GET["ns"] != "") {
					echo '<a href="' . h(substr(ME, 0, -1) . $section) . '">' . h($_GET["ns"]) . '</a> » ';
				}
				foreach ($breadcrumb as $key => $val) {
					$desc = (is_array($val) ? $val[1] : h($val));
					if ($desc != "") {
						echo "<a href='" . h(ME . "$key=") . url_escape(is_array($val) ? $val[0] : $val) . "'>$desc</a> » ";
					}
				}
			}
			echo "$title\n";
		}
		if ($jump) {
			// the fields are outside of #breadcrumb because <form> would close <p>
			echo "<form id='jump-form'>\n";
			hidden_fields_get();
			echo (DB != "" ? input_hidden("db", DB) : "");
			echo (isset($_GET["ns"]) ? input_hidden("ns", $_GET["ns"]) : "");
			echo "</form>\n";
			echo script("jumpSetup();");
		}
	}
	echo "<h2 id='title'>$title_all$doc</h2>\n";
	echo "<div id='ajaxstatus' role='status' class='jsonly'></div>\n";
	restart_session();
	page_messages($error);
	adminer()->serviceWorker();
	$databases = &get_session("dbs");
	if (DB != "" && $databases && !in_array(DB, $databases, true)) {
		$databases = null;
	}
	stop_session();
	define('Adminer\PAGE_HEADER', 1);
	// let the browser download the CSS and JS while we are running the queries for the page body
	ob_flush();
	flush();
	if ($not_found) {
		page_footer($not_found === true ? "" : $not_found);
		exit;
	}
}

/** Print the script maintaining the service worker caching the static files */
function service_worker(): void {
	$register = has_passwords(); // the worker belongs to all connections at once, so it is removed only after logging out of the last one; the login form must not register it back
	$code = ($register
		? "navigator.serviceWorker.register('" . js_escape(preg_replace('~\?.*~', '', ME) . "?file=worker.js&version=6.3.3+dc69754c") . "', {scope: location.pathname}).catch(() => {});"
		: "navigator.serviceWorker.getRegistration().then(registration => registration && registration.unregister());
	caches.keys().then(keys => keys.forEach(key => key.startsWith('adminer-') && caches.delete(key)));"
	);
	echo script("if (navigator.serviceWorker) {\n\t$code\n}");
}

/** Check whether any connection is logged in */
function has_passwords(): bool {
	foreach ((array) $_SESSION["pwds"] as $servers) {
		foreach ($servers as $usernames) {
			foreach ($usernames as $password) {
				if ($password !== null) { // logging out sets the password to null, it doesn't remove the key
					return true;
				}
			}
		}
	}
	return false;
}

/** Send HTTP headers */
function page_headers(): void {
	header("Content-Type: text/html; charset=utf-8");
	header("Cache-Control: no-cache");
	header("X-Frame-Options: deny"); // ClickJacking protection in IE8, Safari 4, Chrome 2, Firefox 3.6.9
	header("X-XSS-Protection: 0"); // prevents introducing XSS in IE8 by removing safe parts of the page
	header("X-Content-Type-Options: nosniff");
	header("Referrer-Policy: origin-when-cross-origin");
	foreach (adminer()->csp(csp()) as $csp) {
		$header = array();
		foreach ($csp as $key => $val) {
			$header[] = "$key $val";
		}
		header("Content-Security-Policy: " . implode("; ", $header));
	}
	adminer()->headers();
}

/** Get Content Security Policy headers
* @return list<string[]> of arrays with directive name in key, allowed sources in value
*/
function csp(): array {
	return array(
		array(
			// 'self' is a fallback for browsers not supporting 'strict-dynamic', 'unsafe-inline' is a fallback for browsers not supporting 'nonce-'
			"script-src" => "'self' 'unsafe-inline' 'nonce-" . get_nonce() . "' 'strict-dynamic'",
			"connect-src" => "'self' https://www.adminer.org",
			"frame-src" => "https://www.adminer.org", // version check without JS
			"object-src" => "'none'",
			"base-uri" => "'none'",
			"form-action" => "'self'",
		),
	);
}

/** Get names and checksums of the used designs
* @return array<string, string[]> filename in key, [design name, hex crc32] in value, name is empty for designs without the marker
*/
function design_checksums(): array {
	$used = array();
	foreach (array_keys(adminer()->css()) as $url) {
		$used[preg_replace('~\?.*~', '', $url)] = true;
	}
	$return = array();
	foreach (array("adminer.css", "adminer-dark.css") as $filename) {
		if ($used[$filename] && file_exists($filename)) {
			preg_match('~^/\* Adminer design ([-\w]+) \*/~', file_get_contents($filename), $match);
			$return[$filename] = array((string) $match[1], Plugins::checksum($filename));
		}
	}
	return $return;
}

/** Get checksums of official designs shipped with this Adminer version
* @return string[] design name with filename in key, hex crc32 in value
*/
function official_design_checksums(): array {
	return array(
		'adminer-dark/adminer-dark.css' => 'a26bcd7b',
		'brade/adminer.css' => 'be4161f0',
		'bueltge/adminer.css' => '1a8f00b4',
		'cpanel/adminer.css' => '59ce604e',
		'dracula/adminer-dark.css' => 'cfaf61dd',
		'esterka/adminer.css' => '1f805f36',
		'flat/adminer.css' => '49a61af9',
		'galkaev/adminer-dark.css' => '16c46f94',
		'haeckel/adminer.css' => '147a3565',
		'hever/adminer.css' => 'c9d1d11c',
		'konya/adminer.css' => '2b409696',
		'lavender-light/adminer.css' => 'bf03f5d7',
		'lucas-sandery/adminer.css' => '6596353',
		'mancave/adminer-dark.css' => 'd9169f12',
		'mvt/adminer.css' => 'ebd3afdc',
		'nette/adminer.css' => 'a8babfc5',
		'ng9/adminer.css' => '488583cf',
		'nicu/adminer.css' => 'bded6cdf',
		'pappu687/adminer.css' => 'b58d128c',
		'paranoiq/adminer.css' => '64d27e5',
		'pepa-linha/adminer.css' => 'baf25f0',
		'pokorny/adminer.css' => 'ee9eea6d',
		'price/adminer.css' => '81be9a85',
		'rmsoft/adminer.css' => '6cd4a237',
		'rmsoft_blue-dark/adminer.css' => '32102a8',
		'rmsoft_blue/adminer.css' => '7d8d5b18',
		'win98/adminer.css' => 'd20077a7',
	);
}

/** Get HTML displaying a new version even without JavaScript
* @return string noscript iframe or empty string
*/
function version_iframe(): string {
	return (isset($_COOKIE["adminer_version"]) || !adminer()->verifyVersion()
		? ""
		: "<noscript><iframe sandbox src='https://www.adminer.org/version/?current=" . VERSION . "&amp;noscript=1'></iframe></noscript>"
	);
}

/** Get a CSP nonce
* @return string Base64 value
*/
function get_nonce(): string {
	static $nonce;
	if (!$nonce) {
		$nonce = base64_encode(rand_string());
	}
	return $nonce;
}

/** Print flash and error messages */
function page_messages(string $error): void {
	$uri = preg_replace('~^[^?]*~', '', $_SERVER["REQUEST_URI"]);
	$messages = idx($_SESSION["messages"], $uri);
	if ($messages) {
		echo "<div class='message'>" . implode("</div>\n<div class='message'>", $messages) . "</div>" . script("messagesPrint();");
		unset($_SESSION["messages"][$uri]);
	}
	if ($error) {
		echo "<div class='error'>$error</div>\n";
	}
	if (adminer()->error) { // separate <div>
		echo "<div class='error'>" . adminer()->error . "</div>\n";
	}
}

/** Print HTML footer
* @param ''|'auth'|'db'|'ns' $missing
*/
function page_footer(string $missing = ""): void {
	echo "</div>\n\n<div id='foot' class='foot'>\n<div id='menu' role='navigation' aria-label='" . lang(109) . "'>\n";
	adminer()->navigation($missing);
	echo "</div>\n";
	if ($missing != "auth") {
		?>
<form method="post">
<p class="logout">
<span title="<?php echo lang(50); ?>"><?php echo h($_GET["username"]) . "\n"; ?></span>
<input type='submit' name='logout' value='<?php echo lang(110); ?>' id='logout'>
<?php echo adminer()->donation() . "\n"; ?>
<?php echo input_token(); ?>
</form>
<?php
	}
	echo "</div>\n\n";
	echo script("setupSubmitHighlight(document);");
}

?>
<?php
/** PHP implementation of XXTEA encryption algorithm
* @author Ma Bingyao <andot@ujn.edu.cn>
* @link http://www.coolcode.cn/?action=show&id=128
*/

function int32(int $n): int {
	while ($n >= 2147483648) {
		$n -= 4294967296;
	}
	while ($n <= -2147483649) {
		$n += 4294967296;
	}
	return (int) $n;
}

/**
* @param int[] $v
*/
function long2str(array $v, bool $w): string {
	$s = '';
	foreach ($v as $val) {
		$s .= pack('V', $val);
	}
	if ($w) {
		return substr($s, 0, end($v));
	}
	return $s;
}

/**
* @return int[]
*/
function str2long(string $s, bool $w): array {
	$v = array_values(unpack('V*', str_pad($s, 4 * ceil(strlen($s) / 4), "\0")));
	if ($w) {
		$v[] = strlen($s);
	}
	return $v;
}

function xxtea_mx(int $z, int $y, int $sum, int $k): int {
	return int32((($z >> 5 & 0x7FFFFFF) ^ $y << 2) + (($y >> 3 & 0x1FFFFFFF) ^ $z << 4)) ^ int32(($sum ^ $y) + ($k ^ $z));
}

/** Cipher
* @param string $str plain-text password
* @return string binary cipher
*/
function encrypt_string(string $str, string $key): string {
	if ($str == "") {
		return "";
	}
	$key = array_values(unpack("V*", pack("H*", md5($key))));
	$v = str2long($str, true);
	$n = count($v) - 1;
	$z = $v[$n];
	$y = $v[0];
	$q = floor(6 + 52 / ($n + 1));
	$sum = 0;
	while ($q-- > 0) {
		$sum = int32($sum + 0x9E3779B9);
		$e = $sum >> 2 & 3;
		for ($p=0; $p < $n; $p++) {
			$y = $v[$p + 1];
			$mx = xxtea_mx($z, $y, $sum, $key[$p & 3 ^ $e]);
			$z = int32($v[$p] + $mx);
			$v[$p] = $z;
		}
		$y = $v[0];
		$mx = xxtea_mx($z, $y, $sum, $key[$p & 3 ^ $e]);
		$z = int32($v[$n] + $mx);
		$v[$n] = $z;
	}
	return long2str($v, false);
}

/** Decipher
* @param string $str binary cipher
* @return string|false plain-text password
*/
function decrypt_string(string $str, string $key) {
	if ($str == "") {
		return "";
	}
	if (!$key) {
		return false;
	}
	$key = array_values(unpack("V*", pack("H*", md5($key))));
	$v = str2long($str, false);
	$n = count($v) - 1;
	$z = $v[$n];
	$y = $v[0];
	$q = floor(6 + 52 / ($n + 1));
	$sum = int32($q * 0x9E3779B9);
	while ($sum) {
		$e = $sum >> 2 & 3;
		for ($p=$n; $p > 0; $p--) {
			$z = $v[$p - 1];
			$mx = xxtea_mx($z, $y, $sum, $key[$p & 3 ^ $e]);
			$y = int32($v[$p] - $mx);
			$v[$p] = $y;
		}
		$z = $v[$n];
		$mx = xxtea_mx($z, $y, $sum, $key[$p & 3 ^ $e]);
		$y = int32($v[0] - $mx);
		$v[0] = $y;
		$sum = int32($sum - 0x9E3779B9);
	}
	return long2str($v, true);
}

?>
<?php
$permanent = array();
if ($_COOKIE["adminer_permanent"]) {
	foreach (explode(" ", $_COOKIE["adminer_permanent"]) as $val) {
		list($key) = explode(":", $val);
		$permanent[$key] = $val;
	}
}

function add_invalid_login(): void {
	$base = get_temp_dir() . "/adminer-invalid";
	// adminer-invalid may not be writable by us, try the files with random suffixes
	foreach (glob("$base*") ?: array($base) as $filename) {
		$fp = file_open_lock($filename);
		if ($fp) {
			break;
		}
	}
	if (!$fp) {
		$fp = file_open_lock("$base-" . rand_string());
	}
	if (!$fp) {
		return;
	}
	$invalids = json_decode(stream_get_contents($fp), true);
	$time = time();
	if ($invalids) {
		foreach ($invalids as $ip => $val) {
			if ($val[0] < $time) {
				unset($invalids[$ip]);
			}
		}
	}
	$invalid = &$invalids[adminer()->bruteForceKey()];
	if (!$invalid) {
		$invalid = array($time + 30*60, 0); // active for 30 minutes
	}
	$invalid[1]++;
	file_write_unlock($fp, json_encode($invalids));
}

/** @param string[] $permanent */
function check_invalid_login(array &$permanent): void {
	$invalids = array();
	foreach (glob(get_temp_dir() . "/adminer-invalid*") as $filename) {
		$fp = file_open_lock($filename);
		if ($fp) {
			$invalids = json_decode(stream_get_contents($fp), true);
			file_unlock($fp);
			break;
		}
	}
	$key = adminer()->bruteForceKey();
	/** @var array{int, int} */
	$invalid = idx($invalids, $key, array());
	$next_attempt = ($invalid[1] > 29 ? $invalid[0] - time() : 0); // allow 30 invalid attempts
	if ($next_attempt > 0) { //! do the same with permanent login
		$error = lang(111, ceil($next_attempt / 60));
		if ($_SERVER["HTTP_X_FORWARDED_FOR"] != "" && $key == $_SERVER["REMOTE_ADDR"]) {
			// the requests are proxied but the attempts are grouped by the address of the proxy
			$error .= '<br>' . lang(112,
				'<b>login-reverse-proxy</b>',
				" href='https://www.adminer.org/plugins/?version=" . VERSION . "'" . target_blank()
			);
		}
		auth_error($error, $permanent, false); // the credentials are not verified at all when the attempts are exhausted
	}
}

/** Check if the server requires a password, i.e. it doesn't connect without it */
function password_required(): bool {
	// call only when the server is known to be reachable, otherwise it looks like a server requiring a password
	static $return;
	if ($return === null) {
		$return = (bool) get_session("password_required"); // assign before credentials() which can call this function again
		if (!$return) {
			$credentials = adminer()->credentials();
			$return = !is_object(Driver::connect($credentials[0], $credentials[1], ""));
			if ($return) { // we don't remember the opposite - a server can start requiring a password
				set_session("password_required", true);
			}
		}
	}
	return $return;
}

/** Get a link to instructions for protecting Adminer by a password
* @param ?string $password null to generate a random password
* @return string HTML code
*/
function require_password_link(?string $password): string {
	$more_options = "<a href='https://www.adminer.org/password/'" . target_blank() . ">" . lang(113) . "</a>";
	if (!function_exists('password_hash')) { // available since PHP 5.5
		return " $more_options";
	}
	$plugin_password = ($password !== null ? $password : base64_encode(substr(hex2bin(rand_string()), 0, 12)));
	$hash = password_hash($plugin_password, PASSWORD_DEFAULT);
	$filename = "adminer-plugins.php";
	$exists = file_exists("adminer-plugins.php"); // we would overwrite it, it can also hold another sensitive information
	if ($exists) {
		$instructions = ($password !== null
			? lang(114, "<b>$filename</b>")
			: lang(115, "<b>$filename</b>", "<b>$plugin_password</b>")
		);
	} else {
		$filename = "<button name='password_less' value='" . h($hash) . "' class='link'>$filename</button>"; // downloads the file, POST so that a crafted link can't offer the attacker's password
		$instructions = ($password !== null
			? lang(116, $filename)
			: lang(117, $filename, "<b>$plugin_password</b>")
		);
	}
	$line = "\t<a>new</a> Adminer\\Password(<span class='jush-apo'>'" . h($hash) . "'</span>),";
	$return = "<p>$instructions
<pre><code class='jush'>" . ($exists ? $line : "&lt;?php\n<a>return</a> <a>array</a>(\n$line\n);") . "</code></pre>
<p>$more_options
";
	return " <a href='#password-less' class='toggle'>" . lang(118) . "</a>
<div id='password-less' class='hidden'>" . ($exists ? $return : "<form method='post'>\n" . $return . input_token() . "</form>") . "</div>";
}

if (preg_match('~^[-\w$./]+$~', $_POST["password_less"]) && verify_token()) { // the file offered by require_password_link()
	header("Content-Type: application/octet-stream");
	header("Content-Disposition: attachment; filename=adminer-plugins.php");
	echo "<?php\nreturn array(\n\tnew Adminer\\Password('$_POST[password_less]'),\n);\n";
	exit;
}

$auth = $_POST["auth"];
if ($auth && (!adminer()->verifyLoginToken() || verify_token())) { // the token is verified here because the login is processed before the general check
	session_regenerate_id(); // defense against session fixation
	$vendor = $auth["driver"];
	$server = $auth["server"];
	$username = $auth["username"];
	$password = (string) $auth["password"];
	$db = $auth["db"];
	set_password($vendor, $server, $username, $password);
	$_SESSION["db"][$vendor][$server][$username][$db] = true;
	if ($auth["permanent"]) {
		$key = implode("-", array_map('base64_encode', array($vendor, $server, $username, $db)));
		$private = adminer()->permanentLogin(true);
		$permanent[$key] = "$key:" . base64_encode($private ? encrypt_string($password, $private) : "");
		cookie("adminer_permanent", implode(" ", $permanent));
	}
	if (
		!array_diff(array_keys($_POST), array("auth", "token")) // nothing else was posted, so there is no action to perform after the login
		|| $vendor != DRIVER
		|| $server != SERVER
		|| $username !== $_GET["username"] // "0" == "00"
		|| $db != DB
	) {
		redirect(auth_url($vendor, $server, $username, $db));
	}

} elseif ($_POST["logout"] && (!$_SESSION["token"] || verify_token())) {
	Driver::disconnect();
	foreach (array("pwds", "db", "dbs", "queries") as $key) {
		set_session($key, null);
	}
	unset_permanent($permanent);
	redirect(
		substr(preg_replace('~\b(username|db|ns)=[^&]*&~', '', ME), 0, -1),
		lang(119) . ' ' . lang(120, " href='https://www.adminer.org/donation/'" . target_blank())
	);

} elseif ($permanent && !$_SESSION["pwds"]) {
	session_regenerate_id();
	$private = adminer()->permanentLogin();
	foreach ($permanent as $key => $val) {
		list(, $cipher) = explode(":", $val);
		list($vendor, $server, $username, $db) = array_map('base64_decode', explode("-", $key));
		set_password($vendor, $server, $username, decrypt_string(base64_decode($cipher), $private));
		$_SESSION["db"][$vendor][$server][$username][$db] = true;
	}
}

/** Remove credentials from permanent login
* @param string[] $permanent
*/
function unset_permanent(array &$permanent): void {
	foreach ($permanent as $key => $val) {
		list($vendor, $server, $username, $db) = array_map('base64_decode', explode("-", $key));
		if ($vendor == DRIVER && $server == SERVER && $username == $_GET["username"] && $db == DB) {
			unset($permanent[$key]);
		}
	}
	cookie("adminer_permanent", implode(" ", $permanent));
}

/** Render an error message and a login form
* @param string $error HTML
* @param string[] $permanent
* @return never
*/
function auth_error(string $error, array &$permanent, bool $invalid_login = true) {
	$session_name = session_name();
	if (isset($_GET["username"])) {
		header("HTTP/1.1 403 Forbidden"); // 401 requires sending WWW-Authenticate header
		if (($_COOKIE[$session_name] || $_GET[$session_name]) && !$_SESSION["token"]) {
			$error = lang(121);
		} elseif ($invalid_login && ($password = get_password()) !== null) { // no credentials means no failed login, any page can send the visitor here by a cross-site request with ?username=
			restart_session();
			add_invalid_login();
			if ($password === false) {
				$error .= ($error ? '<br>' : '') . lang(122,
					target_blank(),
					'<code>permanentLogin()</code>'
				);
			}
			set_password(DRIVER, SERVER, $_GET["username"], null);
			unset_permanent($permanent);
		}
	}
	if (!$_COOKIE[$session_name] && $_GET[$session_name] && ini_bool("session.use_only_cookies")) {
		$error = lang(123);
	}
	$params = session_get_cookie_params();
	cookie("adminer_key", ($_COOKIE["adminer_key"] ?: rand_string()), $params["lifetime"]);
	if (!is_string($_SESSION["token"])) { // an integer in sessions from Adminer 6.3.0 and older
		$_SESSION["token"] = rand_string(); // this is for next attempt
	}
	page_header(lang(52), $error, null);
	echo "<form method='post'>\n";
	echo "<div>";
	// expired session; a cross-site POST would be performed after the login, a missing Sec-Fetch-Site doesn't exclude it
	if ($_SERVER["HTTP_SEC_FETCH_SITE"] == "same-origin" && hidden_fields($_POST, array("auth", "token"))) {
		echo "<p class='message'>" . lang(124) . "\n";
	}
	echo input_token(); // after hidden_fields() which can print the token of the expired session
	echo "</div>\n";
	adminer()->loginForm();
	echo "</form>\n";
	page_footer("auth");
	exit;
}

if (isset($_GET["username"]) && !class_exists('Adminer\Db')) {
	unset($_SESSION["pwds"][DRIVER]);
	unset_permanent($permanent);
	page_header(lang(125), lang(126, implode(", ", Driver::$extensions)), false);
	page_footer("auth");
	exit;
}

$connection = '';
if (isset($_GET["username"]) && is_string(get_password())) {
	check_invalid_login($permanent);
	$credentials = adminer()->credentials();
	$connection = Driver::connect($credentials[0], $credentials[1], $credentials[2]);
	if (is_object($connection)) {
		Db::$instance = $connection;
		Driver::$instance = new Driver($connection);
		if ($connection->flavor) {
			save_settings(array("vendor-" . DRIVER . "-" . SERVER => get_driver(DRIVER)));
		}
	}
}

$login = null;
if (!is_object($connection) || ($login = adminer()->login($_GET["username"], get_password())) !== true) {
	$error = (is_string($connection) ? nl_br(h($connection)) : (is_string($login) ? $login : lang(35)))
		. (preg_match('~^ | $~', get_password()) ? '<br>' . lang(127) : '');
	auth_error($error, $permanent);
}

if ($_POST["logout"] && $_SESSION["token"] && !verify_token()) {
	page_header(lang(110), lang(128));
	page_footer("db");
	exit;
}

if (!is_string($_SESSION["token"])) {
	$_SESSION["token"] = rand_string(); // defense against cross-site request forgery
}
stop_session(true);

/** @var string */ $error = ''; // HTML
if ($_POST) {
	if (!verify_token()) {
		header("HTTP/1.1 403 Forbidden");
		$error = lang(128) . ' ' . lang(129);
	}

} elseif ($_SERVER["REQUEST_METHOD"] == "POST") {
	// posted form with no data means that post_max_size exceeded because Adminer always sends token at least
	// this branch is not reached with display_startup_errors (on by default since PHP 8.0) because printing the PHP warning about it prevents starting the session
	header("HTTP/1.1 413 Content Too Large");
	$error = lang(130, "<b>post_max_size</b>");
	if (isset($_GET["sql"])) {
		$error .= ' ' . lang(131);
	}
}

?>
<?php
// This file is not used in Adminer Editor.

/** Print select result
* @param Result $result
* @param string[] $orgtables
* @param int|numeric-string $limit
* @param-out int $limit the number of printed rows
* @param bool $edit allow modifying the values by Ctrl+click, the caller must print the result inside a form
* @param-out bool $edit whether at least one value can be modified
* @return string[] $orgtables
*/
function print_select_result($result, ?Db $connection2 = null, array $orgtables = array(), &$limit = 0, &$edit = false): array {
	// the same table can be joined more than once so everything is keyed by the alias, not by the original table
	$links = array(); // colno => alias - create links from these columns
	$indexes = array(); // alias => array(column => colno) - primary keys
	$columns = array(); // alias => array(column => ) - not selected columns in primary key
	$tables = array(); // alias => orgtable
	$primary = array(); // orgtable => array(column => ) - primary key of each table, the aliases share it
	$editable = array(); // colno => array(alias, orgname, is_text) - columns which can be modified
	$types = array(); // colno => type name - used to display the value
	$return = array(); // table => orgtable - mapping to use in EXPLAIN
	$modify = $edit; // $edit is used also for the output value
	$edit = false;
	for ($i=0; (!$limit || $i < $limit) && is_array($row = $result->fetch_row()); $i++) { // a row without columns is an empty array
		if (!$i) {
			echo "<div class='scrollable'>\n";
			echo "<table class='nowrap odds'" . ($modify
				? on('click', 'tableClick') . on('dblclick', 'tableClick') . on('keydown', 'editingKeydown')
				: ""
			) . ">\n";
			echo "<thead><tr>";
			for ($j=0; $j < count($row); $j++) {
				$field = $result->fetch_field();
				$name = $field->name;
				$table = (isset($field->table) ? $field->table : "");
				$orgtable = (isset($field->orgtable) ? $field->orgtable : "");
				$orgname = (isset($field->orgname) ? $field->orgname : $name);
				$type_name = driver()->typeName($field);
				if ($orgtables && JUSH == "sql") { // MySQL EXPLAIN
					$links[$j] = ($name == "table" ? "table=" : ($name == "possible_keys" ? "indexes=" : null));
				} elseif ($orgtable != "") {
					$alias = ($table != "" ? $table : $orgtable); // the drivers not reporting the alias can't tell the aliases apart
					if ($table != "") {
						$return[$table] = $orgtable;
					}
					if (!isset($indexes[$alias])) {
						if (!isset($primary[$orgtable])) {
							// find primary key in each table
							$primary[$orgtable] = array();
							foreach (indexes($orgtable, $connection2) as $index) {
								if ($index["type"] == "PRIMARY") {
									$primary[$orgtable] = array_flip($index["columns"]);
									break;
								}
							}
						}
						$tables[$alias] = $orgtable;
						$indexes[$alias] = $primary[$orgtable];
						$columns[$alias] = $primary[$orgtable];
					}
					if (isset($columns[$alias][$orgname])) {
						unset($columns[$alias][$orgname]);
						$indexes[$alias][$orgname] = $j;
						$links[$j] = $alias;
					} elseif ($modify && isset($field->orgname) && $field->db == DB && !is_blob(array("type" => $type_name))) {
						// the value can be identified only by the drivers reporting the original names, in practice only MySQLi
						$editable[$j] = array($alias, $orgname, preg_match('~text|json|lob~', $type_name));
					}
				}
				$types[$j] = $type_name;
				echo "<th title='" . h(trim(($orgtable != "" ? "$orgtable.$orgname" : ($field->name != $orgname ? $orgname : "")) . " " . $type_name)) . "'>" . h($name)
					. ($orgtables ? doc_link(array(
						'sql' => "explain-output.html#explain_" . strtolower($name),
						'mariadb' => "explain/#the-columns-in-explain-select",
					)) : "")
				;
			}
			foreach ($editable as $j => $cell) {
				if ($columns[$cell[0]]) { // the row is identifiable only if the whole primary key is selected
					unset($editable[$j]);
				}
			}
			echo "<tbody>\n";
		}
		$idfs = array(); // alias => identifier of the row in it, null if a key column is NULL
		foreach ($indexes as $alias => $index) {
			if ($index && !$columns[$alias]) {
				$idf = "";
				foreach ($index as $col => $j) {
					if ($row[$j] === null) { // NULL is ambiguous
						$idf = null;
						break;
					}
					$idf .= "&where[" . url_escape(bracket_escape($col)) . "]=" . url_escape($row[$j]);
				}
				$idfs[$alias] = $idf;
			}
		}
		echo "<tr>";
		foreach ($row as $key => $val) {
			$link = "";
			if (isset($links[$key])) {
				if ($orgtables && JUSH == "sql") { // MySQL EXPLAIN
					$table = $row[array_search("table=", $links)];
					$link = ME . $links[$key] . url_escape($orgtables[$table] != "" ? $orgtables[$table] : $table);
				} elseif (idx($idfs, $links[$key]) !== null) {
					$link = ME . "edit=" . url_escape($tables[$links[$key]]) . $idfs[$links[$key]];
				}
			}
			// the binary values are not converted to hexadecimal as in select
			$html = select_value($val, $link, array('type' => (preg_match('~binary~', $types[$key]) ? 'blob' : $types[$key])), null);
			$attrs = "";
			$cell = idx($editable, $key);
			if ($cell && idx($idfs, $cell[0]) !== null && is_utf8($val)) {
				$edit = true;
				// the same value can be displayed in more rows so it is identified by an attribute instead of by an ID
				$attrs = " data-name='" . h("val[" . bracket_escape($tables[$cell[0]]) . "][" . bracket_escape(substr($idfs[$cell[0]], 1)) . "][" . bracket_escape($cell[1]) . "]")
					. "' data-text='" . ($cell[2] ? 1 : 0) . "'"
					. (html_entity_decode(strip_tags($html), ENT_QUOTES, "UTF-8") !== $val ? " data-value='" . h($val) . "'" : "") // NULL or a text changed by a plugin in selectVal()
				;
			}
			echo "<td" . (preg_match(number_type(), $types[$key]) ? " class='number'" : "") . "$attrs>$html";
		}
	}
	$limit = $i;
	echo ($i ? "</table>\n</div>" : "<p class='message'>" . lang(22)) . "\n";
	return $return;
}

/** Print SQL <textarea> tag
* @param string|list<array{string}> $value
* @param int $error_line line with an error counted from 1, printed in data-error-line for the syntax highlighters to mark it
*/
function textarea(string $name, $value, int $rows = 10, int $cols = 80, string $jush = JUSH, int $error_line = 0, string $labelled_by = ""): void {
	echo "<textarea name='" . h($name) . "' rows='$rows' cols='$cols' class='sqlarea jush-" . h($jush) . "' spellcheck='false' wrap='off'"
		. ($error_line ? " data-error-line='$error_line'" : "")
		. ($labelled_by ? " aria-labelledby='$labelled_by'" : "")
		. ">\n" // \n to preserve the leading newline
	;
	if (is_array($value)) {
		foreach ($value as $val) { // not implode() to save memory
			echo h($val[0]) . "\n\n\n"; // $val == array($query, $time, $elapsed)
		}
	} else {
		echo h($value);
	}
	echo "</textarea>";
}

/** Generate HTML <select> or <input> if $options are empty
* @param string[] $options
*/
function select_input(string $attrs, array $options, ?string $value = "", string $placeholder = ""): string {
	if ($options && $value != "" && !isset($options[$value])) {
		$options = array($value => $value) + $options; // e.g. ORDER BY COUNT(*)
	}
	$tag = ($options ? "select" : "input"); //! a change handler in $attrs fires only on blur for the input, it should use input
	return "<$tag$attrs" . ($options
		? "><option value=''>$placeholder" . optionlist($options, $value, true) . "</select>"
		: " size='10' value='" . h($value) . "' placeholder='$placeholder'>"
	);
}

/** Print one row in JSON object
* @param string $key or "" to close the object
* @param string|int $val
*/
function json_row(string $key, $val = null, bool $escape = true): void {
	static $first = true;
	if ($first) {
		echo "{";
	}
	if ($key != "") {
		echo ($first ? "" : ",") . "\n\t\"" . addcslashes($key, "\r\n\t\"\\/") . '": ' . ($val !== null ? ($escape ? '"' . addcslashes($val, "\r\n\"\\/") . '"' : $val) : 'null');
		$first = false;
	} else {
		echo "\n}\n";
		$first = true;
	}
}

/** Get the collations of all charsets in a single list
* @return list<string>
*/
function flat_collations(): array {
	$collations = collations();
	return (is_array(reset($collations)) ? call_user_func_array('array_merge', array_values($collations)) : $collations);
}

/** Print table columns for type edit
* @param Field $field
* @param list<string> $collations
* @param string[] $foreign_keys
* @param list<string> $extra_types extra types to prepend
*/
function edit_type(string $key, array $field, array $collations, array $foreign_keys = array(), array $extra_types = array()): void {
	$type = (string) $field["type"]; // the type is not set when creating a function
	echo "<td><select name='" . h($key) . "[type]' class='type' aria-labelledby='label-type'" . on_help_value() . ">";
	if ($type && !array_key_exists($type, driver()->types()) && !isset($foreign_keys[$type]) && !in_array($type, $extra_types)) {
		$extra_types[] = $type;
	}
	$structured_types = driver()->structuredTypes();
	if ($foreign_keys) {
		$structured_types[lang(132)] = $foreign_keys;
	}
	echo optionlist(array_merge($extra_types, $structured_types), $type);
	echo "</select><td>";
	echo "<input name='" . h($key) . "[length]' value='" . h($field["length"]) . "' size='3'"
		. (!$field["length"] && preg_match('~var(char|binary)$~', $type) ? " class='required'" : "") //! type="number" with enabled JavaScript
		. " aria-labelledby='label-length'>";
	echo "<td class='options'>";
	echo ($collations
		? "<input list='collations' name='" . h($key) . "[collation]'" . option_types($type, '(' . text_type() . ')$')
			. " value='" . h($field["collation"]) . "' placeholder='(" . lang(133) . ")'>"
		: ''
	);
	echo (driver()->unsigned
		? "<select name='" . h($key) . "[unsigned]'" . option_types($type, '^$|' . number_type()) . '><option>' // ^$ - the type is not known yet
			. optionlist(driver()->unsigned, $field["unsigned"]) . '</select>'
		: ''
	);
	echo (isset($field['on_update']) ? "<select name='" . h($key) . "[on_update]'" . option_types($type, 'timestamp|datetime') . '>' // MySQL supports datetime since 5.6.5
		. optionlist(array("" => "(" . lang(134) . ")", "CURRENT_TIMESTAMP"), (preg_match('~^CURRENT_TIMESTAMP~i', $field["on_update"]) ? "CURRENT_TIMESTAMP" : $field["on_update"]))
		. '</select>' : ''
	);
	echo ($foreign_keys
		? "<select name='" . h($key) . "[on_delete]'" . option_types($type, '`') . "><option value=''>(" . lang(135) . ")"
			. optionlist(explode("|", driver()->onActions), $field["on_delete"]) . "</select>"
		: ""
	);
}

/** Get attributes of an option displayed only for some column types
* @param string $type current column type
* @param string $types regular expression matching the column types displaying the option
* @return string HTML attributes including the leading space
*/
function option_types(string $type, string $types): string {
	// the expression is printed for editingTypeChange() which re-evaluates it after changing the type
	return " data-types='" . h($types) . "'" . (preg_match("~$types~", $type) ? "" : " class='hidden'");
}

/** Filter length value including enums */
function process_length(?string $length): string {
	if (JUSH == "mssql" && preg_match('~^\s*\(?\s*max\s*\)?\s*$~i', $length)) {
		return "(max)"; // the maximum length of varchar, nvarchar and varbinary
	}
	if (JUSH == "oracle" && preg_match('~^\s*\(?\s*(\d+)\s+(CHAR|BYTE)\s*\)?\s*$~i', $length, $match)) {
		return "($match[1] " . strtoupper($match[2]) . ")"; // the length semantics of varchar2 and char
	}
	if (JUSH == "oracle" && preg_match('~^\s*\(?\s*\*\s*,\s*(-?\d+)\s*\)?\s*$~', $length, $match)) {
		return "(*,$match[1])"; // the maximum precision of number, e.g. INTEGER is NUMBER(*,0)
	}
	$enum_length = driver()->enumLength;
	return (preg_match("~^\\s*\\(?\\s*$enum_length(?:\\s*,\\s*$enum_length)*+\\s*\\)?\\s*\$~", $length) && preg_match_all("~$enum_length~", $length, $matches)
		? "(" . implode(",", $matches[0]) . ")"
		: preg_replace('~^[0-9].*~', '(\0)', preg_replace('~[^-0-9,+()[\]]~', '', $length))
	);
}

/** Create the list of values of the IN operator in select
* @return string SQL expression in parentheses
*/
function process_in(string $val): string {
	$val = preg_replace('~^\s*\(\s*(.*?)\s*\)\s*$~s', '\1', $val); // the parentheses are optional
	// quoted values can contain a comma; they are unquoted and quoted again because backslash escapes a quote only in some databases
	$quoted = "'(?:[^']|'')*+'";
	$items = (preg_match("~^\\s*$quoted(?:\\s*,\\s*$quoted)*+\\s*\$~", $val) && preg_match_all("~$quoted~", $val, $matches)
		? array_map('Adminer\idf_unescape', $matches[0])
		: array_map('trim', explode(",", $val))
	);
	// the values are quoted also if they are numbers, an unquoted number can't be compared with a text column
	return "(" . implode(", ", array_map('Adminer\q', $items)) . ")";
}

/** Create the range of the BETWEEN operator in select
* @return string SQL expression "min AND max", "NULL AND NULL" matching nothing if $val isn't two values separated by AND
*/
function process_between(string $val): string {
	// quoted values can contain AND; they are unquoted and quoted again because backslash escapes a quote only in some databases
	$quoted = "('(?:[^']|'')*+')";
	$range = (preg_match("~^\\s*$quoted\\s+AND\\s+$quoted\\s*\$~i", $val, $match)
		? array(idf_unescape($match[1]), idf_unescape($match[2]))
		: preg_split('~\s+AND\s+~i', trim($val))
	);
	// the values are quoted also if they are numbers, an unquoted number can't be compared with a text column
	return (count($range) == 2 ? q($range[0]) . " AND " . q($range[1]) : "NULL AND NULL");
}

/** Create SQL string from field type
* @param FieldType $field
*/
function process_type(array $field, string $collate = "COLLATE"): string {
	return " " . (is_user_type($field["type"]) ? idf_escape($field["type"]) : $field["type"])
		. process_length($field["length"])
		. (preg_match(number_type(), $field["type"]) && in_array($field["unsigned"], driver()->unsigned) ? " $field[unsigned]" : "")
		. (preg_match('~' . text_type() . '~', $field["type"]) && $field["collation"]
			? " $collate " . (JUSH == "mssql" && preg_match('~^\w+$~', $field["collation"]) ? $field["collation"] : q($field["collation"]))
			: ""
		)
	;
}

/** Create SQL string from field
* @param Field $field basic field information
* @param Field $type_field information about field type
* @return list<string> ["field", "type", "NULL", "DEFAULT", "ON UPDATE" or "SRID", "COMMENT", "AUTO_INCREMENT"]
*/
function process_field(array $field, array $type_field): array {
	return array(
		idf_escape(trim($field["field"])),
		process_type($type_field),
		($field["null"] ? " NULL" : " NOT NULL"), // NULL for timestamp
		default_value($field),
		// MySQL requires the same precision as the column
		(preg_match('~timestamp|datetime~', $field["type"]) && $field["on_update"] ? " ON UPDATE $field[on_update]" . process_length($field["length"])
			: (preg_match('~' . geometry_type() . '~', $field["type"]) && $field["srid"] != "" ? " SRID " . number($field["srid"])
			: "")),
		(support("comment") && $field["comment"] != "" ? " COMMENT " . q($field["comment"]) : ""),
		($field["auto_increment"] ? auto_increment() : null),
	);
}

/** Get default value clause
* @param Field $field
*/
function default_value(array $field): string {
	if ($field["default"] === null) {
		return "";
	}
	$default = str_replace("\r", "", $field["default"]);
	$generated = $field["generated"];
	$string = !preg_match('~]$~', $field["length"]) // a PostgreSQL array literal is quoted by starting with {, ARRAY[] is an expression
		&& (preg_match('~char|binary|text|clob|json|enum|set|String~', $field["type"]) || driver()->enumLength($field)); // String - ClickHouse
	// MySQL requires () around expressions except CURRENT_TIMESTAMP, literals like b'1' don't need them
	$parentheses = (JUSH == "sqlite" || (JUSH == "sql" && $field["default_sql"] && !preg_match("~^(current_timestamp(\\(\\d*\\))?|[bx]'[\\da-f]*')$~i", $default)));
	return (in_array($generated, driver()->generated)
		? (JUSH == "mssql" ? " AS ($default)" . ($generated == "VIRTUAL" ? "" : " $generated") : " GENERATED ALWAYS AS ($default) $generated")
		: (preg_match('~^GENERATED ~i', $default)
			? " $default"
			: " DEFAULT " . (!$field["default_sql"] && ($string || preg_match('~^(?![a-z])~i', $default))
				? (JUSH == "sql" && preg_match('~text|json~', $field["type"]) ? "(" . q($default) . ")" : q($default)) // MySQL requires () around default value of text column
				: ($parentheses ? "($default)" : $default)
			)
		)
	);
}

/** Print table interior for fields editing
* @param (Field|RoutineField)[] $fields
* @param list<string> $collations
* @param 'TABLE'|'PROCEDURE'|'FUNCTION' $type
* @param string[] $foreign_keys
*/
function edit_fields(array $fields, array $collations, $type = "TABLE", array $foreign_keys = array()): void {
	$fields = array_values($fields);
	$default_class = (($_POST ? $_POST["defaults"] : get_setting("defaults")) ? "" : " class='hidden'");
	$comment_class = (($_POST ? $_POST["comments"] : get_setting("comments")) ? "" : " class='hidden'");
	echo "<thead><tr>\n";
	echo ($type == "PROCEDURE" ? "<td>" : "");
	echo "<th id='label-name'>" . ($type == "TABLE" ? lang(136) : lang(137));
	echo "<th id='label-type'>" . lang(65) . "<textarea id='enum-edit' rows='4' cols='12' wrap='off' hidden></textarea>" . script("qs('#enum-edit').onblur = editingLengthBlur;");
	echo "<th id='label-length'>" . lang(138);
	echo "<th>" . lang(139); // no label required, options have their own label
	if ($type != "TABLE" && support("routine_default")) {
		echo "<th id='label-default'>" . lang(68);
	}
	if ($type == "TABLE") {
		echo "<th id='label-null'>NULL\n";
		echo "<th><input type='radio' name='auto_increment_col' value=''><abbr id='label-ai' title='" . lang(67) . "'>A_I</abbr>";
		echo doc_link(array(
			'sql' => "example-auto-increment.html",
			'mariadb' => "auto_increment/",
			'sqlite' => "autoinc.html",
			'pgsql' => "datatype-numeric.html#DATATYPE-SERIAL",
			'cockroach' => "serial",
			'mssql' => "t-sql/statements/create-table-transact-sql-identity-property",
		));
		echo "<th id='label-default'$default_class>" . lang(68);
		echo (support("comment") ? "<th id='label-comment'$comment_class>" . lang(66) : "");
	}
	$last_col = !support("move_col"); // the column can be added only to the end
	echo "<td>" . icon("plus", "add[" . ($last_col ? count($fields) : 0) . "]", "+", lang(140), ($last_col ? on('click', 'editingAddLastRow') : ""));
	echo "<tbody" . on('click', 'editingClick') . on('input', 'editingInput') . on('keydown', 'editingKeydown') . ">\n";
	foreach ($fields as $i => $field) {
		$i++;
		$orig = $field[($_POST ? "orig" : "field")];
		$display = (isset($_POST["add"][$i-1]) || (isset($field["field"]) && !idx($_POST["drop_col"], $i))) && (support("drop_col") || $orig == "");
		echo "<tr" . ($display ? "" : " hidden") . ">\n";
		echo ($type == "PROCEDURE" ? "<td>" . html_select("fields[$i][inout]", explode("|", driver()->inout), $field["inout"]) : "") . "<th>";
		echo (support("move_col") ? icon("move", "", "↕", lang(141)) . " " : "");
		if ($display) {
			echo "<input name='fields[$i][field]' value='" . h($field["field"]) . "' data-maxlength='64' autocapitalize='off' aria-labelledby='label-name'"
				. (isset($_POST["add"][$i-1]) ? " autofocus" : "") . ">";
		}
		echo input_hidden("fields[$i][orig]", $orig);
		edit_type("fields[$i]", $field, $collations, $foreign_keys);
		if ($type != "TABLE" && support("routine_default")) {
			echo "<td><input name='fields[$i][default]' value='" . h($field["default"]) . "' aria-labelledby='label-default'>";
		}
		if ($type == "TABLE") {
			echo (JUSH == "sql" && min_version(8, 99)
				? "<input type='number' name='fields[$i][srid]'" . option_types((string) $field["type"], geometry_type())
					. " value='" . h($field["srid"]) . "' min='0' placeholder='(SRID)' title='SRID'>"
				: ""
			);
			echo "<td><label class='block'>" . checkbox("fields[$i][null]", 1, $field["null"], "", "", "", "label-null") . "</label>";
			echo "<td><label class='block'><input type='radio' name='auto_increment_col' value='$i'" . ($field["auto_increment"] ? " checked" : "") . " aria-labelledby='label-ai'></label>";
			echo "<td$default_class>" . html_select("fields[$i][generated]", array_merge(array("", "DEFAULT", "DEFAULT SQL"), driver()->generated), $field["generated"], "", "label-default") . " ";
			$attrs = " name='fields[$i][default]' aria-labelledby='label-default'";
			$value = h($field["default"]);
			// \n to preserve the leading newline
			echo (preg_match('~\n~', $field["default"]) ? "<textarea$attrs rows='2' cols='30' style='vertical-align: bottom;'>\n$value</textarea>" : "<input$attrs value='$value'>");
			if (support("comment")) {
				$attrs = " name='fields[$i][comment]' data-maxlength='" . (min_version(5.5) ? 1024 : 255) . "' aria-labelledby='label-comment'";
				echo "<td$comment_class>" . adminer()->commentInput('COLUMN', $attrs, $field["comment"]);
			}
		}
		echo "<td>";
		echo (support("move_col") ? icon("plus", "add[$i]", "+", lang(140)) . " " : "");
		echo ($orig == "" || support("drop_col") ? icon("cross", "drop_col[$i]", "x", lang(142)) : "");
	}
}

/** Add or remove field
* @param Field[] $fields
* @param-out (Field|array{})[] $fields
*/
function process_fields(array &$fields): bool {
	if ($_POST["add"]) {
		$fields = array_values($fields);
		array_splice($fields, key($_POST["add"]), 0, array(array()));
	}
	return $_POST["add"] || $_POST["drop_col"];
}

/** Drop old object and create a new one
* @param string $drop drop old object query
* @param string $create create new object query
* @param string $drop_created drop new object query, used if DDL is not transactional
* @param string $test create test object query, used if DDL is not transactional
* @param string $drop_test drop test object query, used if DDL is not transactional
* @return void redirect on success
*/
function drop_create(
	string $drop,
	string $create,
	string $drop_created,
	string $test,
	string $drop_test,
	string $location,
	string $message_drop,
	string $message_alter,
	string $message_create,
	string $old_name,
	string $new_name
): void {
	if ($_POST["drop"]) {
		query_redirect($drop, $location, $message_drop);
	} elseif ($old_name == "") {
		query_redirect($create, $location, $message_create);
	} elseif (support("transaction_ddl")) {
		driver()->begin();
		queries_redirect($location, $message_alter, queries($drop) && queries($create) && driver()->commit());
		driver()->rollback(); // after queries_redirect() to not overwrite error
	} elseif ($old_name != $new_name) {
		$created = queries($create);
		queries_redirect($location, $message_alter, $created && queries($drop));
		if ($created && $drop_created) { // the name of the new object may be generated by the server
			queries($drop_created);
		}
	} else {
		queries_redirect(
			$location,
			$message_alter,
			queries($test) && queries($drop_test) && queries($drop) && queries($create)
		);
	}
}

/** Generate SQL query for creating trigger
* @param Trigger $row
*/
function create_trigger(string $on, array $row): string {
	$timing_event = " $row[Timing] $row[Event]" . (preg_match('~ OF~', $row["Event"]) ? " $row[Of]" : ""); // SQL injection
	return "CREATE TRIGGER "
		. idf_escape($row["Trigger"])
		. (JUSH == "mssql" ? $on . $timing_event : $timing_event . $on)
		. preg_replace('~[\s;]+$~', '', " $row[Type]\n$row[Statement]")
		. ";"
	;
}

/** Quote string by dollar quoting which doesn't escape anything, e.g. $$string$$ */
function q_dollar(string $string): string {
	$delimiter = '$$';
	while (strpos($string . $delimiter, $delimiter) != strlen($string)) { // the delimiter must not be inside the string nor overlap its end
		$delimiter = '$_' . substr($delimiter, 1);
	}
	return $delimiter . $string . $delimiter;
}

/** Get the SQL keywords preceding the collation of a routine parameter */
function routine_collate(?string $collation): string {
	static $charsets = array();
	if ($collation && !$charsets) {
		foreach (collations() as $charset => $vals) {
			// MariaDB collations usable with all charsets are grouped under an empty charset
			foreach ((array) $vals as $val) {
				$charsets[$val] = $charset;
			}
		}
	}
	// MySQL doesn't accept COLLATE alone in a routine parameter
	return ($charsets[$collation] ? "CHARACTER SET " . q($charsets[$collation]) . " " : "") . "COLLATE";
}

/** Generate SQL query for creating routine
* @param 'PROCEDURE'|'FUNCTION' $routine
* @param Routine $row
*/
function create_routine($routine, array $row): string {
	$set = array();
	$fields = $row["fields"];
	ksort($fields); // enforce fields order
	foreach ($fields as $field) {
		if ($field["field"] != "") {
			$inout = (preg_match("~^(" . driver()->inout . ")\$~", $field["inout"]) ? $field["inout"] : "");
			$default = (support("routine_default") && $field["default"] != "" ? (JUSH == "mssql" ? " = " : " DEFAULT ") . $field["default"] : ""); // an SQL expression
			// T-SQL prefixes the parameters by @ which can't be escaped (SQL injection), it puts OUTPUT after the type and accepts no COLLATE
			$set[] = "\n  " . (JUSH == "mssql"
				? "@$field[field]" . process_type($field) . $default . ($inout ? " $inout" : "")
				: ($inout ? "$inout " : "") . idf_escape($field["field"]) . process_type($field, routine_collate($field["collation"])) . $default
			);
		}
	}
	$definer = "";
	$options = array();
	foreach (routine_options($routine) as $key => $values) {
		$value = idx($row["options"], $key, "");
		if ($key == "DEFINER") { // DEFINER precedes the routine type, it is not a characteristic
			$definer = ($value ? " $key=" . implode("@", array_map('Adminer\q', explode("@", $value, 2))) : "");
		} elseif (!$values) {
			if ($value != "") {
				$options[] = "$key " . q($value);
			}
		} elseif ($value != reset($values) && in_array($value, $values)) { // print only the non-default characteristics, the value must be verified because it's not escaped
			$options[] = $value;
		}
	}
	$language = $row["language"];
	$definition = preg_replace('~[\s;]+$~', '', $row["definition"]);
	$dollar_quote = (JUSH == "pgsql" || ($language && $language != "sql")); // PostgreSQL quotes the body in all languages, MySQL only in the external ones
	$parameters = ($set ? implode(",", $set) . "\n" : "");
	return "CREATE$definer $routine "
		. table(trim($row["name"]))
		// T-SQL doesn't accept empty parentheses in a procedure, a function requires them even if it has no parameter
		. (JUSH == "mssql" && $routine == "PROCEDURE" ? rtrim($parameters) : " ($parameters)")
		. ($routine == "FUNCTION" ? "\nRETURNS" . process_type($row["returns"], routine_collate($row["returns"]["collation"])) : "")
		. ($language ? " LANGUAGE $language" : "")
		. ($options ? "\n" . implode(" ", $options) : "")
		. ($dollar_quote ? " AS " . q_dollar("\n" . trim($definition) . "\n") : (JUSH == "mssql" ? "\nAS" : "") . "\n$definition;")
	;
}

/** Remove the definer of the logged user from a CREATE command */
function remove_definer(string $query): string {
	$definer = implode("@", array_map('Adminer\idf_escape', explode("@", logged_user(), 2))); // the same rule as in routine(), the definer of another account must be preserved
	return preg_replace('(^([A-Z =]+) DEFINER=' . preg_quote($definer) . ')', '\1', $query);
}

/** Get the name of a new object by Adminer::namePattern()
* @param 'PRIMARY'|'UNIQUE'|'INDEX'|'FULLTEXT'|'SPATIAL'|'VECTOR'|'FOREIGN'|'CHECK'|'TRIGGER' $type
* @param list<string> $columns
*/
function object_name(string $type, string $table, array $columns): string {
	return str_replace(array("{table}", "{columns}"), array($table, implode("_", $columns)), adminer()->namePattern($type));
}

/** Format foreign key to use in SQL query
* @param ForeignKey $foreign_key
* @param string $name empty to let the database choose it
*/
function format_foreign_key(array $foreign_key, string $name = ""): string {
	$db = $foreign_key["db"];
	$ns = $foreign_key["ns"];
	return ($name != "" ? " CONSTRAINT " . idf_escape($name) : "") . " FOREIGN KEY (" . implode(", ", array_map('Adminer\idf_escape', $foreign_key["source"])) . ") REFERENCES "
		. ($db != "" && $db != $_GET["db"] ? idf_escape($db) . "." : "")
		. ($ns != "" && $ns != $_GET["ns"] ? idf_escape($ns) . "." : "")
		. idf_escape($foreign_key["table"])
		. " (" . implode(", ", array_map('Adminer\idf_escape', $foreign_key["target"])) . ")" //! reuse $name - check in older MySQL versions
		. (preg_match("~^(" . driver()->onActions . ")\$~", $foreign_key["on_delete"]) ? " ON DELETE $foreign_key[on_delete]" : "")
		. (preg_match("~^(" . driver()->onActions . ")\$~", $foreign_key["on_update"]) ? " ON UPDATE $foreign_key[on_update]" : "")
		. ($foreign_key["deferrable"] ? " $foreign_key[deferrable]" : "")
	;
}

/** Add a file to TAR
* @param TmpFile $tmp_file
* @return void prints the output
*/
function tar_file(string $filename, $tmp_file): void {
	$return = pack("a100a8a8a8a12a12", $filename, 644, 0, 0, decoct($tmp_file->size), decoct(time()));
	$checksum = 8*32; // space for checksum itself
	for ($i=0; $i < strlen($return); $i++) {
		$checksum += ord($return[$i]);
	}
	$return .= sprintf("%06o\0 ", $checksum);
	echo $return;
	echo str_repeat("\0", 512 - strlen($return));
	$tmp_file->send();
	echo str_repeat("\0", 511 - ($tmp_file->size + 511) % 512);
}

/** Get the version of the database system as used in its documentation URLs */
function doc_version(): string {
	$server_info = connection()->server_info;
	if (JUSH == 'oracle') {
		// the version is the major number of e.g. "Oracle Database 19c ... Version 19.3.0.0.0", PDO reports the version alone
		// Oracle names the releases by the year since 18 and publishes only those under it; 12.2 and older have a layout of their own, so they get the oldest documentation JUSH links
		preg_match('~(?:.* |^)(\d+)\.\d+\.\d+\.\d+\.\d+~s', $server_info, $match);
		return ($match[1] >= 18 ? $match[1] : "19");
	}
	// MySQL uses calendar versioning since 26.7 so the URL needs both the year and the month the two most significant digits give the documented version of PostgreSQL (18, 9.6) and MS SQL (16)
	// CockroachDB also documents each year and month (v25.4)
	$regexp = (JUSH == 'sql' || connection()->flavor == 'cockroach' ? '~^\d+\.\d+~' : '~^\d\.?\d~');
	$version = (preg_match($regexp, $server_info, $match) ? $match[0] : "");
	if (JUSH == 'mssql') {
		// MS SQL identifies the versions by monikers: https://learn.microsoft.com/en-us/sql/sql-server/versioning-system-monikers-ui-sql-server
		// Azure SQL Database reports the version of SQL Server 2014 which is not documented anymore, SQL Server 2017 is the oldest documented version
		//! SERVERPROPERTY('EngineEdition') would distinguish Managed Instance (azuresqldb-mi-current), Synapse (azure-sqldw-latest) and Fabric (fabric-sqldb) but it costs an extra query
		return ($version >= 15 ? "sql-server-ver$version" : ($version == 12 ? "azuresqldb-current" : "sql-server-2017"));
	}
	return $version;
}

/** Create link to database documentation
* @param string[] $paths JUSH => $path
* @param string $text HTML code (🕮 is not on Mac)
* @return string HTML code
*/
function doc_link(array $paths, string $text = "📖"): string {
	$version = doc_version();
	$urls = array(
		'sql' => "https://dev.mysql.com/doc/refman/$version/en/",
		'sqlite' => "https://www.sqlite.org/",
		'pgsql' => "https://www.postgresql.org/docs/" . (connection()->flavor == 'cockroach' ? "current" : $version) . "/",
		'mssql' => "https://learn.microsoft.com/en-us/sql/",
		'oracle' => "https://docs.oracle.com/en/database/oracle/oracle-database/$version/",
	);
	if (connection()->flavor == 'maria') {
		$urls['sql'] = "https://mariadb.com/kb/en/";
		$paths['sql'] = ($paths['mariadb'] ?: str_replace(".html", "/", $paths['sql']));
	}
	if (connection()->flavor == 'cockroach' && $paths['cockroach']) { // the others link the PostgreSQL documentation
		$urls['pgsql'] = "https://docs.cockroachlabs.com/docs/v$version/";
		$paths['pgsql'] = $paths['cockroach'];
	}
	return ($paths[JUSH]
		? " <a href='" . h($urls[JUSH] . $paths[JUSH] . (JUSH == 'mssql' ? "?view=$version" : "")) . "'" . target_blank() . " class='doc' title='" . lang(143) . "'>$text</a>"
		: ""
	);
}

/** Compute size of database
* @return string formatted
*/
function db_size(string $db): string {
	if (!connection()->select_db($db)) {
		return "?";
	}
	$return = 0;
	foreach (table_status() as $table_status) {
		$return += $table_status["Data_length"] + $table_status["Index_length"];
	}
	return adminer()->formatSizeValue($return);
}

/** Print SET NAMES if utf8mb4 might be needed */
function set_utf8mb4(string $create): void {
	static $set = false;
	if (!$set && preg_match('~\butf8mb4~i', $create)) { // possible false positive
		$set = true;
		echo "SET NAMES " . charset(connection()) . ";\n\n";
	}
}

?>
<?php
if (DB == "" && isset($_GET["ns"])) {	// menu form for changing DB preserves ns which leads to this combination
	redirect(remove_from_uri('ns'), null, 301);
}

if (
	!(DB != ""
		? connection()->select_db(DB)
		: isset($_GET["sql"]) || isset($_GET["dump"]) || isset($_GET["database"]) || isset($_GET["processlist"]) || isset($_GET["privileges"]) || isset($_GET["user"]) || isset($_GET["variables"])
			|| $_GET["script"] == "connect"
	)
) {
	if (DB != "" || $_GET["refresh"]) {
		restart_session();
		set_session("dbs", null);
	}
	if (DB != "") {
		page_header(lang(17) . ": " . h(DB), adminer()->error(), true, "", "db");
	} else {
		if (!isset($_GET["db"]) && support("single_db")) { // there is nothing to choose from, take the user to the only database
			$databases = adminer()->databases();
			if ($databases) {
				redirect(ME . "db=" . url_escape($databases[0]));
			}
		}

		if ($_POST["db"] && !$error) {
			queries_redirect(substr(ME, 0, -1), lang(144), drop_databases($_POST["db"]));
		}

		page_header(lang(145), $error, false);
		echo "<p class='links'>\n";
		foreach (
			array(
				'database' => lang(146),
				'privileges' => lang(86),
				'processlist' => lang(95),
				'variables' => lang(96),
				'status' => lang(97),
			) as $key => $val
		) {
			if (support($key)) {
				echo "<a href='" . h(ME) . "$key='>$val</a>\n";
			}
		}
		echo "<p>" . lang(147, get_driver(DRIVER), "<b>" . h(connection()->server_info) . "</b>", "<b>" . connection()->extension . "</b>") . "\n";
		echo "<p>" . lang(148, "<b>" . h(logged_user()) . "</b>") . "\n";

		$databases = adminer()->databases();
		$filter = $_GET["filter"]; // sent by the Ctrl+K box without JavaScript
		if ($filter != "") {
			foreach ($databases as $key => $db) {
				if (stripos($db, $filter) === false) {
					unset($databases[$key]);
				}
			}
		}
		if ($databases) {
			$scheme = support("scheme");
			echo "<form method='post'>\n";
			echo "<table class='checkable odds'" . on('click', 'tableClick') . on('dblclick', 'tableClick') . ">\n";
			echo "<thead><tr>"
				. (support("database") ? "<td class='hover'>" : "")
				// the databases are sorted by name, except in MS SQL which doesn't order them at all
				. "<th" . (JUSH != 'mssql' ? " aria-sort='ascending'" : "") . ">" . lang(17)
				. (get_session("dbs") !== null ? " - <a href='" . h(ME) . "refresh=1'>" . lang(149) . "</a>" : "")
				. "<th>" . lang(150)
				. "<th>" . lang(151)
				. "<th>" . lang(152) . " - <a href='" . h(ME) . "dbsize=1'" . on('click', 'ajaxSetHtml', ME . "script=connect") . ">" . lang(153) . "</a>"
				. "<tbody>\n"
			;

			$databases = ($_GET["dbsize"] ? count_tables($databases) : array_flip($databases));
			$i = 0;
			foreach ($databases as $db => $tables) {
				$root = h(preg_replace('~&db=[^&]*~', '', ME)) . "db=" . url_escape($db); // ME contains an empty db= if the user got here from the only database
				$id = "db-" . ($i++);
				echo "<tr>" . (support("database") ? "<td class='hover'>" . checkbox("db[]", $db, in_array($db, (array) $_POST["db"]), "", "", "", $id) : "");
				echo "<th><a href='$root' id='$id'>" . h($db) . "</a>";
				$collation = h(db_collation($db, array()));
				echo "<td>" . (support("database") ? "<a href='$root" . ($scheme ? "&amp;ns=" : "") . "&amp;database=' title='" . lang(82) . "'>$collation</a>" : $collation);
				echo "<td align='right'><a href='$root&amp;schema=' id='tables-" . h($db) . "' title='" . lang(85) . "'>" . ($_GET["dbsize"] ? format_number($tables) : "?") . "</a>";
				echo "<td align='right' id='size-" . h($db) . "'>" . ($_GET["dbsize"] ? db_size($db) : "?");
				echo "\n";
			}

			echo "</table>\n";
			echo (support("database")
				? "<div class='footer'><div>\n"
					. "<fieldset><legend>" . lang(154) . " <span id='selected'></span></legend><div>\n"
					. "<input type='hidden' name='all' value=''" . on('click', 'countDbs') . ">\n" // used by trCheck()
					. "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm() . ">\n"
					. "</div></fieldset>\n"
					. "</div></div>\n"
				: ""
			);
			echo input_token();
			echo "</form>\n";
			echo script("tableCheck();");
		}

		$adminer = adminer();
		$plugins = ($adminer instanceof Plugins ? $adminer->plugins : array());
		$drivers = ($adminer instanceof Plugins ? $adminer->drivers : array());
		$designs = design_checksums();
		if ($plugins || $drivers || $designs) {
			$checksums = ($adminer instanceof Plugins ? $adminer->checksums() : array());
			$official = Plugins::officialChecksums();

			$update_link = function (string $url): string {
				return " (<a href='$url'" . target_blank() . " class='update'>" . VERSION . "</a>)";
			};

			$plugin_version = function (string $file) use ($checksums, $official, $update_link): string {
				return ($checksums[$file] && $official[$file] && $checksums[$file] !== $official[$file] // unknown plugins are never reported; !== because e.g. '1e5' == '100000'
					? $update_link("https://www.adminer.org/plugins/?version=" . VERSION)
					: ""
				);
			};

			echo "<div class='plugins'>\n";
			echo "<h3>" . lang(156) . "</h3>\n<ul>\n";
			foreach ($plugins as $plugin) {
				$reflection = new \ReflectionObject($plugin);
				$description = Plugins::describe($plugin);
				echo "<li><b>" . h(Plugins::pluginName($plugin)) . "</b>" . ($description != "" ? ": $description" : "")
					. $plugin_version(basename((string) $reflection->getFileName(), '.php'))
					. "\n"
				;
			}
			foreach ($drivers as $id => $name) {
				echo "<li><b>" . h($id) . "</b>: " . h($name) . $plugin_version(basename((string) $adminer->driverFiles[$id], '.php')) . "\n";
			}
			if ($designs) {
				$official_designs = official_design_checksums();
				foreach ($designs as $filename => $design) {
					list($name, $checksum) = $design;
					$official_design = $official_designs["$name/$filename"];
					echo "<li><b>" . h($filename) . "</b>" . h($name ? ": $name" : "")
						. ($official_design && $official_design !== $checksum ? $update_link("https://www.adminer.org/?version=" . VERSION . "#extras") : "") // unknown designs are never reported
						. "\n"
					;
				}
			}
			echo "</ul>\n";
			adminer()->pluginsLinks();
			echo "</div>\n";
		}
	}

	page_footer("db");
	exit;
}

if (support("scheme")) {
	if (DB != "" && $_GET["ns"] !== "") {
		if (!isset($_GET["ns"])) { // when the user goes to a database, take him to the default schema
			redirect(preg_replace('~&db=[^&]+~', '\0&ns=' . url_escape(get_schema()), relative_uri()));
		}
		if (!set_schema($_GET["ns"])) {
			page_header(lang(16) . h(": $_GET[ns]"), adminer()->error(), true, "", "ns");
		}
	}
}


adminer()->afterConnect();

?>
<?php
class TmpFile {
	/** @var resource */ private $handler;
	/** @visibility protected(set) */ public int $size = 0;

	function __construct() {
		$this->handler = tmpfile();
	}

	function write(string $contents): void {
		$this->size += strlen($contents);
		fwrite($this->handler, $contents);
	}

	function send(): void {
		fseek($this->handler, 0);
		fpassthru($this->handler);
		fclose($this->handler);
	}
}


if ($_GET["select"] != "" && ($_POST["edit"] || $_POST["clone"]) && !$_POST["save"]) {
	$_GET["edit"] = $_GET["select"];
}
// this is matched by compile.php
if (isset($_GET["callf"])) {
	$_GET["call"] = $_GET["callf"];
}
if (isset($_GET["function"])) {
	$_GET["procedure"] = $_GET["function"];
}

if (isset($_GET["download"])) {
	?>
<?php
$TABLE = $_GET["download"];
$fields = fields($TABLE);
header("Content-Type: application/octet-stream");
$values = array_merge((array) $_GET["where"], (array) $_GET["val"]); // val[] holds the values of the conditions with a function
header("Content-Disposition: attachment; filename=" . friendly_url("$TABLE-" . implode("_", $values)) . "." . friendly_url($_GET["field"]));
$select = array(idf_escape($_GET["field"]));
$result = driver()->select($TABLE, $select, array(where($_GET, $fields)), $select);
$row = ($result ? $result->fetch_row() : array());
echo driver()->value($row[0], $fields[$_GET["field"]]);
exit; // don't output footer

} elseif (isset($_GET["table"])) {
	?>
<?php
$TABLE = $_GET["table"];
$fields = fields($TABLE);
if (!$fields) {
	$error = adminer()->error();
}
$table_status = table_status1($TABLE);
$name = adminer()->tableName($table_status);
$error = $error ?: h($table_status["Error"]); // the servers return an error instead of the comment of a table which cannot be opened

page_header(
	($fields && is_view($table_status) ? $table_status['Engine'] == 'materialized view' ? lang(157) : lang(158) : lang(159)) . ": " . ($name != "" ? $name : h($TABLE)),
	$error,
	array(),
	"",
	(!$fields && driver()->primary == ""), // an empty table has no fields in the drivers without a schema
	($fields ? doc_link(array(JUSH => driver()->tableHelp($TABLE, is_view($table_status)))) : "")
);

$rights = array();
foreach ($fields as $key => $field) {
	$rights += $field["privileges"];
}
adminer()->selectLinks($table_status, (isset($rights["insert"]) || !support("table") ? "" : null));

$comment = $table_status["Comment"];
if ($comment != "") {
	echo "<p class='nowrap'>" . lang(66) . ": " . adminer()->commentValue('TABLE', $comment) . "\n";
}

if ($fields) {
	adminer()->tableStructurePrint($fields, $table_status);
}

/** Print links to tables
* @param list<array{table: string, ns: string}> $tables
*/
function tables_links(array $tables): void {
	echo "<ul>\n";
	foreach ($tables as $row) {
		$link = preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($row["ns"]), ME);
		echo "<li><a href='" . h($link . "table=" . url_escape($row["table"])) . "'>" . ($row["ns"] != $_GET["ns"] ? "<b>" . h($row["ns"]) . "</b>." : "") . h($row["table"]) . "</a>";
	}
	echo "</ul>\n";
}

$inherits = driver()->inheritsFrom($TABLE);
if ($inherits) {
	echo "<h3>" . lang(160) . "</h3>\n";
	tables_links($inherits);
}

if (support("indexes") && driver()->supportsIndex($table_status)) {
	echo "<div>\n";
	echo "<h3 id='indexes'>" . lang(161) . "</h3>\n";
	$indexes = indexes($TABLE);
	if ($indexes) {
		adminer()->tableIndexesPrint($indexes, $table_status);
	}
	if (driver()->supportsAlterIndex($table_status)) {
		echo '<p class="links hover"><a href="' . h(ME) . 'indexes=' . url_escape($TABLE) . '">' . lang(162) . "</a>\n";
	}
	echo "</div>\n";
}

if (!is_view($table_status) && driver()->supportsAlterTable($table_status)) {
	if (fk_support($table_status)) {
		echo "<div>\n";
		echo "<h3 id='foreign-keys'>" . lang(132) . "</h3>\n";
		$foreign_keys = foreign_keys($TABLE);
		$alterable = function_exists('Adminer\alter_table'); // IGDB only reads foreign keys
		if ($foreign_keys) {
			echo "<table>\n";
			echo "<thead><tr><th>" . lang(163) . "<th>" . lang(164) . "<th>" . lang(135) . "<th>" . lang(134) . ($alterable ? "<td class='hover'>" : "") . "<tbody>\n";
			$i = 0;
			foreach ($foreign_keys as $name => $foreign_key) {
				$id = "fk-" . ($i++);
				echo "<tr" . (!is_int($name) ? " title='" . h($name) . "'" : "") . ">"; // SQLite and IGDB identify foreign keys by their position
				echo "<th id='$id'><i>" . implode("</i>, <i>", array_map('Adminer\h', $foreign_key["source"])) . "</i>";
				$link = ($foreign_key["db"] != ""
					? preg_replace('~&db=[^&]*~', "&db=" . url_escape($foreign_key["db"]), ME)
					: ($foreign_key["ns"] != "" ? preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($foreign_key["ns"]), ME) : ME)
				);
				echo "<td><a href='" . h($link . "table=" . url_escape($foreign_key["table"])) . "'>"
					. ($foreign_key["db"] != "" && $foreign_key["db"] != DB ? "<b>" . h($foreign_key["db"]) . "</b>." : "")
					. ($foreign_key["ns"] != "" && $foreign_key["ns"] != $_GET["ns"] ? "<b>" . h($foreign_key["ns"]) . "</b>." : "")
					. h($foreign_key["table"])
					. "</a>"
				;
				echo "(<i>" . implode("</i>, <i>", array_map('Adminer\h', $foreign_key["target"])) . "</i>)";
				echo "<td>" . h($foreign_key["on_delete"]);
				echo "<td>" . h($foreign_key["on_update"]);
				echo ($alterable
					? '<td class="hover"><a href="' . h(ME . 'foreign=' . url_escape($TABLE) . '&name=' . url_escape($name)) . '"'
						. " id='$id-alter' aria-labelledby='$id-alter $id'>" . lang(165) . '</a>'
					: ''
				);
				echo "\n";
			}
			echo "</table>\n";
		}
		echo ($alterable ? '<p class="links hover"><a href="' . h(ME) . 'foreign=' . url_escape($TABLE) . '">' . lang(166) . "</a>\n" : '');
		echo "</div>\n";
	}

	if (support("check")) {
		echo "<div>\n";
		echo "<h3 id='checks'>" . lang(167) . "</h3>\n";
		$check_constraints = driver()->checkConstraints($TABLE);
		if ($check_constraints) {
			echo "<table>\n";
			$i = 0;
			foreach ($check_constraints as $key => $val) {
				$id = "check-" . ($i++);
				echo "<tr" . ($key != $val ? " title='" . h($key) . "'" : "") . ">"; // SQLite identifies unnamed checks by their clause
				echo "<td id='$id'><code class='sql jush-" . JUSH . "'>" . shorten_utf8(preg_replace('~\s+~', ' ', ltrim($val)), 80, "</code>");
				echo "<td class='hover'><a href='" . h(ME . 'check=' . url_escape($TABLE) . '&name=' . url_escape($key)) . "' id='$id-alter' aria-labelledby='$id-alter $id'>"
					. lang(165) . "</a>";
				echo "\n";
			}
			echo "</table>\n";
		}
		echo '<p class="links hover"><a href="' . h(ME) . 'check=' . url_escape($TABLE) . '">' . lang(168) . "</a>\n";
		echo "</div>\n";
	}
}

if (support(is_view($table_status) ? "view_trigger" : "trigger") && driver()->supportsAlterTable($table_status)) {
	echo "<div>\n";
	echo "<h3 id='triggers'>" . lang(169) . "</h3>\n";
	$triggers = triggers($TABLE);
	if ($triggers) {
		echo "<table>\n";
		$i = 0;
		foreach ($triggers as $key => $val) {
			$id = "trigger-" . ($i++);
			echo "<tr valign='top'><td>" . h($val[0]) . "<td>" . h($val[1]) . "<th id='$id'>" . h($key)
				. "<td class='hover'><a href='" . h(ME . 'trigger=' . url_escape($TABLE) . '&name=' . url_escape($key)) . "' id='$id-alter' aria-labelledby='$id-alter $id'>"
				. lang(165) . "</a>";
			$routine = $val[2];
			if ($routine) { // PostgreSQL triggers only call a function which is what users usually want to alter
				$routine_link = preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($routine["ns"]), ME) . 'function=' . url_escape($routine["function"]) . '&name=' . url_escape($routine["name"]);
				echo ", <a href='" . h($routine_link) . "' title='" . h($routine["name"]) . "' id='$id-function' aria-labelledby='$id-function $id'>" . lang(170) . "</a>";
			}
			echo "\n";
		}
		echo "</table>\n";
	}
	echo '<p class="links hover"><a href="' . h(ME) . 'trigger=' . url_escape($TABLE) . '">' . lang(171) . "</a>\n";
	echo "</div>\n";
}

$shadow = driver()->shadowTables($TABLE);
if ($shadow) {
	echo "<h3 id='shadow-tables'>" . lang(172) . "</h3>\n";
	tables_links($shadow);
}

$inherited = driver()->inheritedTables($TABLE);
if ($inherited) {
	echo "<h3 id='partitions'>" . lang(173) . "</h3>\n";
	$partition = driver()->partitionsInfo($TABLE);
	if ($partition) {
		echo "<p><code class='sql jush-" . JUSH . "'>BY " . h("$partition[partition_by]($partition[partition])") . "</code>\n";
	}
	tables_links($inherited);
}

} elseif (isset($_GET["schema"])) {
	?>
<?php
page_header(lang(85), "", array(), h(DB . ($_GET["ns"] ? ".$_GET[ns]" : "")));

/** Get the column of a table, the referenced tables are placed right of the tables referencing them
* @param array<string, mixed[]> $referenced target table => referencing tables
* @param int[] $columns table => column, the computed columns are added to it
*/
function schema_column(string $table, array $referenced, array &$columns): int {
	if (!isset($columns[$table])) {
		$columns[$table] = 0; // stops the recursion in reference cycles
		foreach ((array) idx($referenced, $table) as $name => $refs) {
			if ($name != $table) { // a self-reference doesn't move the table
				$columns[$table] = max($columns[$table], schema_column($name, $referenced, $columns) + 1);
			}
		}
	}
	return $columns[$table];
}

/** Get type class to use in CSS
* @return string|void class=''
*/
function type_class(string $type) {
	foreach (
		array(
			'char' => 'text',
			'date' => 'time|year',
			'binary' => 'blob',
			'enum' => 'set',
		) as $key => $val
	) {
		if (preg_match("~$key|$val~", $type)) {
			return " class='$key'";
		}
	}
}

/** @var array{float, float}[] */
$table_pos = array();
$table_pos_js = array();
$table_pos_default = array();
/** @var float[][] */
$field_pos = array(); // table => field => position
$SCHEMA = ($_GET["schema"] ?: $_COOKIE["adminer_schema-" . str_replace(".", "_", DB)]); // $_COOKIE["adminer_schema"] was used before 3.2.0 //! ':' in table name
preg_match_all('~([^:]+):([-0-9.]+)x([-0-9.]+)(_|$)~', $SCHEMA, $matches, PREG_SET_ORDER);
foreach ($matches as $i => $match) {
	$table_pos[$match[1]] = array((float) $match[2], (float) $match[3]);
	$table_pos_js[] = "\n\t'" . js_escape($match[1]) . "': [ $match[2], $match[3] ]";
}

/** @var array{fields:Field[], pos:array{float, float}, references:string[][][]}[] */
$schema = array(); // table => array("fields" => array(name => field), "pos" => array(top, left), "references" => array(table => array(left => array(source, target))))
$referenced = array(); // target_table => array(table => array(left => target_column))
/** @var array<string, mixed[][]> */
$foreign_keys = array(); // table => foreign keys
$all_fields = driver()->allFields();
/** @var bool[] */
$hidden = array(); // tables hidden by a plugin, their references are not displayed either
$table_statuses = array();
foreach (table_status('', true) as $table => $table_status) {
	if (!is_view($table_status)) {
		if (adminer()->tableName($table_status) != "" && !$table_status["dependent"]) {
			$table_statuses[$table] = $table_status;
		} else {
			$hidden[$table] = true;
		}
	}
}
foreach ($table_statuses as $table => $table_status) {
	$pos = 0;
	$schema[$table]["fields"] = array();
	foreach ($all_fields[$table] as $field) {
		$pos += 1.25;
		$field_pos[$table][$field["field"]] = $pos;
		$schema[$table]["fields"][$field["field"]] = $field;
	}
	foreach (adminer()->foreignKeys($table) as $val) {
		// the target must be displayed too, otherwise the reference would be drawn as a line ending in nothing
		if ($val["db"] == "" && $val["ns"] == "" && !$hidden[$val["table"]]) {
			$foreign_keys[$table][] = $val;
			$referenced[$val["table"]][$table] = array(); // the lefts are computed after the layout
		}
	}
}

// arrange the tables in a grid, the columns are given by the foreign keys
/** @var int[] */
$columns = array(); // table => column
$grid = array(); // column => tables
/** @var float[] */
$widths = array(); // column => width in em
/** @var int[] */
$gutters = array(); // column => number of reference lines left of the column
foreach (array_keys($schema) as $name) {
	schema_column($name, $referenced, $columns);
}
arsort($columns); // process the rightmost tables first, their columns are final when the tables referencing them are moved
foreach ($columns as $name => $column) {
	// move the table as far right as its references allow, a reference spanning several columns would be drawn over the tables in between
	$min = null;
	foreach ((array) idx($foreign_keys, $name) as $val) {
		if ($val["table"] != $name && $schema[$val["table"]]) {
			$min = ($min === null ? $columns[$val["table"]] : min($min, $columns[$val["table"]]));
		}
	}
	$columns[$name] = max($column, (int) $min - 1);
}
/** @var float[] */
$table_width = array(); // table => width
foreach ($schema as $name => $table) {
	$column = $columns[$name];
	$grid[$column][] = $name;
	$text_width = .75 * strlen($name); // the table name is bold so its characters are wider than the columns
	foreach ($table["fields"] as $field) {
		$text_width = max($text_width, .65 * strlen($field["field"]));
	}
	// strlen() overestimates multi-byte names on purpose, a too narrow table would be overlapped by the reference lines
	$table_width[$name] = ceil($text_width) + 1; // whole em keeps the computed positions free of rounding errors
	$widths[$column] = max(idx($widths, $column, 0), $table_width[$name]);
}
foreach ($foreign_keys as $name => $vals) {
	foreach ($vals as $val) {
		// the line is drawn right of the referencing table, or left of it if the referenced table is not in a column to the right
		$gutter = $columns[$name] + (idx($columns, $val["table"], $columns[$name]) > $columns[$name] ? 1 : 0);
		$gutters[$gutter] = idx($gutters, $gutter, 0) + 1;
	}
}
ksort($grid);

$height = 0;
$width = 0;
$column_left = 0;
$prev_column = null;
/** @var float[] */
$table_left = array(); // table => left
foreach ($grid as $column => $tables) {
	if ($prev_column !== null) {
		// 1 em for the reference line, .7 em of space, round() to not print the rounding errors of .1
		$column_left = round($column_left + $widths[$prev_column] + 1.7 + idx($gutters, $column, 0) * .1, 1);
		// order the tables by the average position of the tables they are connected to
		$order = array();
		foreach ($tables as $name) {
			$sum = 0;
			$count = 0;
			$neighbors = array_keys((array) idx($referenced, $name));
			foreach ((array) idx($foreign_keys, $name) as $val) {
				$neighbors[] = $val["table"]; // array_column() is available since PHP 5.5
			}
			foreach ($neighbors as $name2) {
				if ($schema[$name2] && $columns[$name2] < $column) {
					$sum += $schema[$name2]["pos"][0];
					$count++;
				}
			}
			$order[$name] = ($count ? $sum / $count : $height); // tables without a placed neighbor go to the bottom
		}
		asort($order);
		$tables = array_keys($order);
	}
	$top = 0;
	foreach ($tables as $name) {
		$pos = 1.25 * count($schema[$name]["fields"]);
		$schema[$name]["pos"] = ($table_pos[$name] ?: array($top, $column_left)); // the saved position wins but the table still occupies its slot
		$table_left[$name] = $schema[$name]["pos"][1];
		$top += 2.5 + $pos;
		$height = max($height, $schema[$name]["pos"][0] + 2.5 + $pos);
		$width = max($width, round($schema[$name]["pos"][1] + $widths[$column], 1));
		if (!$table_pos[$name]) {
			$table_pos_default[] = "\n\t'" . js_escape($name) . "': [ " . $schema[$name]["pos"][0] . ", " . $schema[$name]["pos"][1] . " ]";
		}
	}
	$prev_column = $column;
}

// draw the reference lines 1 em right of the referencing table, the referenced table connects to them by its left edge
/** @var array<numeric-string, bool> */
$lefts = array();
$base_lefts = array();
foreach ($foreign_keys as $name => $vals) {
	foreach ($vals as $val) {
		$target_left = idx($table_left, $val["table"], $table_left[$name]);
		$source_right = $table_left[$name] + $widths[$columns[$name]]; // right of the whole column, a line right of a narrower table would cross the wider ones
		$right = ($target_left - 1 > $source_right); // a self-reference or a dragged table can put the referenced table elsewhere, then draw the line left of both, as before 6.0.1
		$left = ($right ? $source_right + 1 : min($table_left[$name], $target_left) - 1);
		$base = idx($base_lefts, (string) $left, 0);
		$base_lefts[(string) $left] = $base + 1;
		$left = round($right ? min($left + $base * .1, $target_left - 1) : $left - $base * .1, 1);
		while ($lefts[(string) $left]) {
			// find free $left
			$left -= .0001;
		}
		$schema[$name]["references"][$val["table"]][(string) $left] = array($val["source"], $val["target"]);
		$referenced[$val["table"]][$name][(string) $left] = $val["target"];
		$lefts[(string) $left] = true;
	}
}

?>
<div id="schema" style="height: <?php echo $height; ?>em; width: <?php echo $width; ?>em;">
<script<?php echo nonce(); ?>>
const tablePos = {<?php echo implode(",", $table_pos_js) . "\n"; ?>};
const tablePosDefault = {<?php echo implode(",", $table_pos_default) . "\n"; ?>};
const em = qs('#schema').offsetHeight / <?php echo $height; ?>;
document.onmousemove = schemaMousemove;
document.onmouseup = event => schemaMouseup(event, '<?php echo js_escape(DB); ?>');
</script>
<?php
foreach ($schema as $name => $table) {
	// the width is definite so that the browser doesn't have to measure the table to resolve the 100% of the references
	echo "<div class='table'" . on('mousedown', 'schemaMousedown') . " style='top: " . $table["pos"][0] . "em; left: " . $table["pos"][1] . "em; width: " . $table_width[$name] . "em;'>";
	echo '<a href="' . h(ME) . 'table=' . url_escape($name) . '"><b>' . h($name) . "</b></a>";

	foreach ($table["fields"] as $field) {
		$val = '<span' . type_class($field["type"])
			. ' title="' . h($field["type"] . ($field["length"] ? "($field[length])" : "") . ($field["null"] ? " NULL" : '')) . '">'
			. h($field["field"]) . '</span>';
		echo "<br>" . ($field["primary"] ? "<i>$val</i>" : $val);
	}

	foreach ((array) $table["references"] as $target_name => $refs) {
		foreach ($refs as $left => $ref) {
			$left1 = $left - $table["pos"][1];
			// a positive $left1 means that the target is in a column to the right, then the line leaves this table on its right edge
			// 100% is the width of the table which is not known here, calc() lets the browser compute it
			$style = ($left1 > 0 ? "left: 100%; width: calc($left1" . "em - 100%)" : "left: $left1" . "em");
			$width = ($left1 > 0 ? "100%" : (-$left1) . "em");
			$i = 0;
			foreach ($ref[0] as $source) {
				echo "\n<div class='references' title='" . h($target_name) . "' id='refs$left-" . ($i++) . "' style='$style"
					. "; top: " . $field_pos[$name][$source] . "em; padding-top: .5em;'>"
					. "<div style='border-top: 1px solid gray; width: $width;'></div></div>"
				;
			}
		}
	}

	foreach ((array) $referenced[$name] as $target_name => $refs) {
		foreach ($refs as $left => $targets) {
			$left1 = $left - $table["pos"][1];
			$i = 0;
			foreach ($targets as $target) {
				echo "\n<div class='references arrow' title='" . h($target_name) . "' id='refd$left-" . ($i++) . "' style='left: $left1" . "em; top: " . $field_pos[$name][$target] . "em;'>"
					. "<div style='height: .5em; border-bottom: 1px solid gray; width: " . (-$left1) . "em;'></div>"
					. "</div>"
				;
			}
		}
	}

	echo "\n</div>\n";
}

foreach ($schema as $name => $table) {
	foreach ((array) $table["references"] as $target_name => $refs) {
		if ($schema[$target_name]) { // otherwise table in another schema
			foreach ($refs as $left => $ref) {
				$min_pos = $height;
				$max_pos = -10;
				foreach ($ref[0] as $key => $source) {
					$pos1 = $table["pos"][0] + $field_pos[$name][$source];
					$pos2 = $schema[$target_name]["pos"][0] + $field_pos[$target_name][$ref[1][$key]];
					$min_pos = min($min_pos, $pos1, $pos2);
					$max_pos = max($max_pos, $pos1, $pos2);
				}
				echo "<div class='references' id='refl$left' style='left: $left" . "em; top: $min_pos"
					. "em; padding: .5em 0;'><div style='border-right: 1px solid gray; margin-top: 1px; height: " . ($max_pos - $min_pos) . "em;'></div></div>\n";
			}
		}
	}
}
?>
</div>
<p class="links"><a href="<?php echo h(ME . "schema=" . url_escape($SCHEMA)); ?>" id="schema-link"><?php echo lang(174); ?></a>
<?php
} elseif (isset($_GET["dump"])) {
	?>
<?php
$TABLE = $_GET["dump"];

if ($_POST && !$error) {
	$default = array("auto_increment" => '');
	foreach (array("type", "routine", "event", "trigger") as $support) {
		if (support($support)) {
			$default[$support . "s"] = '';
		}
	}
	save_settings(
		array_intersect_key($_POST + $default, array_flip(array("output", "format", "db_style", "schema_style", "table_style", "data_style")) + $default),
		"adminer_export"
	);
	$all = (DB == "" || $_GET["ns"] === ""); // all tables of the selected databases or schemas, set_schema() changes $_GET["ns"]
	$tables = array_flip((array) $_POST["tables"]) + array_flip((array) $_POST["data"]);
	$ext = dump_headers(
		(count($tables) == 1 ? key($tables) : DB),
		($all || count($tables) > 1)
	);
	$is_sql = preg_match('~sql~', $_POST["format"]);

	if ($is_sql) {
		echo "-- Adminer " . VERSION . " " . get_driver(DRIVER) . " " . str_replace("\n", " ", connection()->server_info) . " dump\n\n";
		if (JUSH == "sql") {
			echo "SET NAMES utf8;
SET time_zone = '+00:00';
SET foreign_key_checks = 0;
" . ($_POST["data_style"] ? "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';
" : "") . "
";
			connection()->query("SET time_zone = '+00:00'");
			connection()->query("SET sql_mode = ''");
		}
	}

	$style = $_POST["db_style"];
	$databases = array(DB);
	if (DB == "") {
		$databases = $_POST["databases"];
		if (is_string($databases)) {
			$databases = explode("\n", rtrim(str_replace("\r", "", $databases), "\n"));
		}
	}

	foreach ((array) $databases as $db) {
		adminer()->dumpDatabase($db);
		if (connection()->select_db($db)) {
			if ($is_sql && $style) {
				echo use_sql($db, $style) . ";\n\n";
			}

			foreach (($_GET["ns"] === "" ? (array) $_POST["schemas"] : (DB != "" || !support("scheme") ? array("") : adminer()->schemas())) as $schema) {
				if ($schema != "") {
					if (DB == "" && information_schema(DB, $schema)) {
						continue;
					}
					set_schema($schema);
				}
				if ($is_sql && $_POST["schema_style"] && function_exists('Adminer\use_schema_sql')) {
					echo use_schema_sql($_GET["ns"], $_POST["schema_style"]) . ";\n\n";
				}

				$statuses = ($_POST["table_style"] || $_POST["data_style"] ? table_status('', true) : array());
				$exported = array(); // tables and views whose structure is exported
				$data_tables = array(); // tables and views whose data is exported
				foreach ($statuses as $name => $table_status) {
					if ($all || in_array($name, (array) $_POST["tables"])) {
						$exported[$name] = $table_status;
					}
					if ($all || in_array($name, (array) $_POST["data"])) {
						$data_tables[$name] = $table_status;
					}
				}

				if ($is_sql) {
					// the tables are dropped before the types and routines they use
					if ($_POST["table_style"] == "DROP+CREATE" && function_exists('Adminer\drop_sql')) {
						echo drop_sql($exported);
					}
					if ($_POST["data_style"] == "TRUNCATE+INSERT" && function_exists('Adminer\truncate_all_sql')) {
						$truncated = array();
						foreach ($data_tables as $name => $table_status) {
							// tables re-created below are empty, the others exist in the database and can hold data
							if (!is_view($table_status) && !($_POST["table_style"] == "DROP+CREATE" && isset($exported[$name]))) {
								$truncated[] = $name;
							}
						}
						echo truncate_all_sql($truncated);
					}
					$out = "";

					if ($_POST["types"]) {
						//! types are exported in alphabetical order, not in the order of their dependencies
						foreach (types() as $id => $type) {
							$definition = type_definition($id);
							$object = ($definition["kind"] == 'd' ? "DOMAIN" : "TYPE");
							if ($definition["definition"]) {
								$out .= ($style != 'DROP+CREATE' ? "DROP $object IF EXISTS " . table($type) . ";;\n" : "")
									. "CREATE $object " . table($type) . " $definition[definition];\n\n";
							} else {
								$out .= "-- Could not export type " . preg_replace('~[\r\n]+~', ' ', $type) . "\n\n"; // a line break in the name would end the comment
							}
						}
					}

					if ($_POST["routines"]) {
						foreach (routines() as $row) {
							$name = $row["ROUTINE_NAME"];
							$routine = $row["ROUTINE_TYPE"];
							$info = routine($row["SPECIFIC_NAME"], $routine);
							if ($info["definition"] != "") { // empty if only the definer and privileged users can see it, CREATE without it would be invalid
								$create = create_routine($routine, array("name" => $name) + $info);
								set_utf8mb4($create);
								$out .= ($style != 'DROP+CREATE' ? "DROP $routine IF EXISTS " . table($name) . ";;\n" : "") . "$create;\n\n";
							} else {
								$out .= "-- Could not export " . strtolower($routine) . " " . preg_replace('~[\r\n]+~', ' ', $name) . "\n\n"; // a line break in the name would end the comment
							}
						}
					}

					if ($_POST["events"]) {
						foreach (get_rows("SHOW EVENTS", null, "-- ") as $row) {
							$create = remove_definer(get_val("SHOW CREATE EVENT " . idf_escape($row["Name"]), 3));
							set_utf8mb4($create);
							$out .= ($style != 'DROP+CREATE' ? "DROP EVENT IF EXISTS " . idf_escape($row["Name"]) . ";;\n" : "") . "$create;;\n\n";
						}
					}

					echo ($out && JUSH == 'sql' ? "DELIMITER ;;\n\n$out" . "DELIMITER ;\n\n" : $out);
				}

				if ($_POST["table_style"] || $_POST["data_style"]) {
					$views = array();
					// partitions are created after their parent and hold its rows
					$partitions = array();
					$queue = array();
					foreach ($statuses as $name => $table_status) {
						if (isset($statuses[$table_status["partition_of"]])) {
							$partitions[$table_status["partition_of"]][] = $name;
						} else {
							$queue[] = $name;
						}
					}
					$ordered = array();
					while ($queue) {
						$name = array_shift($queue);
						$ordered[$name] = $statuses[$name];
						$queue = array_merge((array) $partitions[$name], $queue);
					}
					foreach ($ordered as $name => $table_status) {
						$table = array_key_exists($name, $exported);
						$data = (array_key_exists($name, $data_tables) && !array_intersect((array) $partitions[$name], array_keys($data_tables)));
						if ($table || $data) {
							$tmp_file = null;
							if ($ext == "tar") {
								$tmp_file = new TmpFile;
								ob_start(array($tmp_file, 'write'), 1e5);
							}

							adminer()->dumpTable($name, ($table ? $_POST["table_style"] : ""), (is_view($table_status) ? 2 : 0));
							if (is_view($table_status)) {
								$views[] = $name;
							} elseif ($data) {
								$fields = fields($name);
								$select = array("*");
								$convert_fields = convert_fields($fields, $fields);
								if ($convert_fields) {
									$select[] = substr($convert_fields, 2); // 2 - strlen(", ")
								}
								adminer()->dumpData($name, $_POST["data_style"], "", $select); // empty query - the driver selects the rows
							}
							if ($is_sql && $_POST["triggers"] && $table && ($triggers = trigger_sql($name))) {
								echo "\nDELIMITER ;;\n$triggers\nDELIMITER ;\n";
							}

							if ($ext == "tar") {
								ob_end_flush();
								tar_file((DB != "" ? "" : "$db/") . "$name.csv", $tmp_file);
							} elseif ($is_sql) {
								echo "\n";
							}
						}
					}

					// add FKs after creating tables (except in MySQL which uses SET FOREIGN_KEY_CHECKS=0)
					if ($is_sql && $_POST["table_style"] && function_exists('Adminer\foreign_keys_sql')) {
						foreach ($exported as $name => $table_status) {
							if (!is_view($table_status)) {
								echo foreign_keys_sql($name);
							}
						}
					}

					if ($is_sql) { // views are exported by the loop above in other formats
						foreach ($views as $view) {
							adminer()->dumpTable($view, $_POST["table_style"], 1);
						}
					}

					if ($ext == "tar") {
						echo pack("x1024"); // TAR ends with two zero blocks
					}
				}
			}
		}
	}

	adminer()->dumpFooter();
	exit;
}

page_header(lang(91), $error, ($_GET["export"] != "" ? array("table" => $_GET["export"]) : array()), h(DB));
?>

<form method="post">
<table class="layout">
<?php
$db_style = array('', 'USE', 'DROP+CREATE', 'CREATE');
$schema_style = (JUSH == "mssql" ? array('', 'DROP+CREATE', 'CREATE') : $db_style); // MS SQL has nothing like search_path
$table_style = array('', 'DROP+CREATE', 'CREATE');
$data_style = array('', 'TRUNCATE+INSERT', 'INSERT');
if (JUSH == "sql") { //! use insertUpdate() in all drivers
	$data_style[] = 'INSERT+UPDATE';
}
$row = get_settings("adminer_export");
if (!$row) {
	$row = array("output" => "text", "format" => "sql", "db_style" => (DB != "" ? "" : "CREATE"), "schema_style" => "", "table_style" => "DROP+CREATE", "data_style" => "INSERT");
}

echo "<tr><th>" . lang(175) . "<td>" . html_radios("output", adminer()->dumpOutput(), $row["output"]) . "\n";

echo "<tr><th>" . lang(176) . "<td>" . html_radios("format", adminer()->dumpFormat(), $row["format"]) . "\n";

echo (JUSH == "sqlite" ? "" : "<tr><th>" . lang(17) . "<td>" . html_select('db_style', $db_style, $row["db_style"])
	. (support("type") ? checkbox("types", 1, $row["types"], lang(0)) : "")
	. (support("routine") ? checkbox("routines", 1, $row["routines"], lang(87)) : "")
	. (support("event") ? checkbox("events", 1, $row["events"], lang(89)) : "")
);

echo (function_exists('Adminer\use_schema_sql') ? "<tr><th>" . lang(16) . "<td>" . html_select('schema_style', $schema_style, $row["schema_style"]) : "");

echo "<tr><th>" . lang(151) . "<td>" . html_select('table_style', $table_style, $row["table_style"])
	. checkbox("auto_increment", 1, $row["auto_increment"], lang(67))
	. (support("trigger") ? checkbox("triggers", 1, $row["triggers"], lang(169)) : "")
;

echo "<tr><th>" . lang(177) . "<td>" . html_select('data_style', $data_style, $row["data_style"]);
?>
</table>
<?php adminer()->dumpPrint(); ?>
<p><input type='submit' value='<?php echo lang(91); ?>'>
<?php echo input_token(); ?>

<table<?php echo on('click', 'dumpClick'); ?>>
<?php
$prefixes = array();
if ($_GET["ns"] === "" && support("scheme")) { // a driver without schemas has none to list even with an empty ns in the URL
	echo "<thead><tr><th style='text-align: left;'>";
	echo "<label class='block'><input type='checkbox' id='check-schemas' checked class='jsonly' title='" . lang(178) . "'"
		. on('click', 'formCheck', '^schemas\[') . ">" . lang(16) . "</label>";
	echo "<tbody>\n";
	foreach (adminer()->schemas() as $schema) {
		if (!information_schema(DB, $schema)) {
			echo "<tr><td>" . checkbox("schemas[]", $schema, true, $schema, "", "block") . "\n";
		}
	}
} elseif (DB != "") {
	$checked = ($TABLE != "" ? "" : " checked");
	echo "<thead><tr>";
	echo "<th style='text-align: left;'><label class='block'><input type='checkbox' id='check-tables'$checked class='jsonly' title='" . lang(178) . "'"
		. on('click', 'formCheck', '^tables\[') . ">" . lang(159) . "</label>";
	echo "<th style='text-align: right;'><label class='block'>" . lang(177) . "<input type='checkbox' id='check-data'$checked class='jsonly' title='" . lang(178) . "'"
		. on('click', 'formCheck', '^data\[') . "></label>";
	echo "<tbody>\n";

	$views = "";
	$tables_list = tables_list();
	foreach ($tables_list as $name => $type) {
		$prefix = preg_replace('~_.*~', '', $name);
		$checked = ($TABLE == "" || $TABLE == (substr($TABLE, -1) == "%" ? "$prefix%" : $name)); //! % may be part of table name
		$print = "<tr><td>" . checkbox("tables[]", $name, $checked, $name, "", "block");
		if ($type !== null && !preg_match('~table~i', $type)) {
			$views .= "$print\n";
		} else {
			echo "$print<td align='right'><label class='block'><span id='Rows-" . h($name) . "'></span>" . checkbox("data[]", $name, $checked) . "</label>\n";
		}
		$prefixes[$prefix]++;
	}
	echo $views;

	if ($tables_list) {
		echo script("ajaxSetHtml('" . js_escape(ME) . "script=db');");
	}

} else {
	$databases = adminer()->databases();
	echo "<thead><tr><th style='text-align: left;'>";
	echo "<label class='block'>"
		. ($databases
			? "<input type='checkbox' id='check-databases'" . ($TABLE == "" ? " checked" : "") . " class='jsonly' title='" . lang(178) . "'" . on('click', 'formCheck', '^databases\[') . ">"
			: "")
		. lang(17)
		. "</label>"
	;
	echo "<tbody>\n";
	if ($databases) {
		foreach ($databases as $db) {
			if (!information_schema($db)) {
				$prefix = preg_replace('~_.*~', '', $db);
				echo "<tr><td>" . checkbox("databases[]", $db, $TABLE == "" || $TABLE == "$prefix%", $db, "", "block") . "\n";
				$prefixes[$prefix]++;
			}
		}
	} else {
		echo "<tr><td><textarea name='databases' rows='10' cols='20'></textarea>";
	}
}
?>
</table>
</form>
<?php
$first = true;
foreach ($prefixes as $key => $val) {
	if ($key != "" && $val > 1) {
		echo ($first ? "<p>" : " ") . "<a href='" . h(ME) . "dump=" . url_escape("$key%") . "'>" . h($key) . "</a>";
		$first = false;
	}
}

} elseif (isset($_GET["privileges"])) {
	?>
<?php
page_header(lang(86));

echo '<p class="links"><a href="' . h(ME) . 'user=">' . lang(179) . "</a>";

$result = connection()->query("SELECT User, Host FROM mysql." . (DB == "" ? "user" : "db WHERE " . q(DB) . " LIKE Db") . " ORDER BY Host, User");
$grant = $result;
if (!$result) {
	// list logged user, information_schema.USER_PRIVILEGES lists just the current user too
	$result = connection()->query("SELECT SUBSTRING_INDEX(CURRENT_USER, '@', 1) AS User, SUBSTRING_INDEX(CURRENT_USER, '@', -1) AS Host");
}

echo "<form><p>\n";
hidden_fields_get();
echo input_hidden("db", DB);
echo ($grant ? "" : input_hidden("grant"));
echo "<table class='odds'>\n";
echo "<thead><tr><th>" . lang(50) . "<th>" . lang(48) . "<td class='hover'><tbody>\n";

$i = 0;
while ($row = $result->fetch_assoc()) {
	$id = "user-" . ($i++);
	echo "<tr><td id='$id'>" . h($row["User"]);
	echo "<td id='$id-host'>" . h($row["Host"]);
	echo '<td class="hover"><a href="' . h(ME . 'user=' . url_escape($row["User"]) . '&host=' . url_escape($row["Host"])) . '"'
		. " id='$id-edit' aria-labelledby='$id-edit $id $id-host'>" . lang(20) . "</a>\n";
}

if (!$grant || DB != "") {
	echo "<tr><td><input name='user' autocapitalize='off'>";
	echo "<td><input name='host' value='localhost' autocapitalize='off'>";
	echo "<td class='hover'><input type='submit' value='" . lang(20) . "'>\n";
}

echo "</table>\n";
echo "</form>\n";

} elseif (isset($_GET["sql"])) {
	?>
<?php
$line_comment = driver()->lineComment();
$space = "(?:\\s|\xEF\xBB\xBF|/\\*[\s\S]*?\\*/|(?:$line_comment)[^\n]*\n?|--\r?\n)"; // BOM - SQLite skips it
// PHP doesn't support setting SQLITE_LIMIT_ATTACHED; SQLite skips empty statements, a leading ; is possible with DELIMITER
$sqlite_attach = "~^(?:$space|;)*+(ATTACH|VACUUM\\b.*\\bINTO)\\b~is";

if (!$error && $_POST["export"] && JUSH == "sqlite" && preg_match($sqlite_attach, $_POST["query"], $match) !== 0) {
	$error = lang(180, preg_match('~ATTACH~i', $match[1]) ? 'ATTACH' : 'VACUUM INTO');
}

if (!$error && $_POST["export"]) {
	save_settings(array("output" => $_POST["output"], "format" => $_POST["format"]), "adminer_import");
	dump_headers("sql");
	if ($_POST["format"] == "sql") {
		echo "$_POST[query]\n";
	} else {
		adminer()->dumpTable("", "");
		adminer()->dumpData("", "table", $_POST["query"]);
		adminer()->dumpFooter();
	}
	exit;
}

if (!$error && $_POST["val"]) { // modified by Ctrl+click in the result, the button name is not sent by the implicit submission
	$affected = 0;
	$success = true;
	$cells = array(); // data-name => HTML of the stored value
	$rows_count = 0;
	foreach ($_POST["val"] as $rows) {
		$rows_count += count($rows);
	}
	$begin = $rows_count > 1 && driver()->begin();
	foreach ($_POST["val"] as $table_idf => $rows) {
		$table = bracket_escape($table_idf, true); // true - back
		$fields = fields($table);
		$table_indexes = indexes($table);
		foreach ($rows as $idf => $row) {
			parse_str(bracket_escape($idf, true), $where); // true - back
			$unique = array();
			foreach ($where["where"] as $key => $val) {
				$unique[bracket_escape($key, true)] = $val; // true - back
			}
			// the condition must identify a single row, otherwise the UPDATE would affect the other ones
			if (!$fields || $where["null"] || array_diff_key($unique, $fields) || !unique_array($unique, $table_indexes)) {
				$success = false;
				break 2;
			}
			$set = array();
			$select = array(); // column identifier in the request => column name
			foreach ($row as $key_idf => $val) {
				$key = bracket_escape($key_idf, true); // true - back
				$field = idx($fields, $key);
				if (!$field) { // the column is offered only if it exists so this is a forged request
					$success = false;
					break 3;
				}
				// a generated column and a missing privilege are reported by the database
				$set[idf_escape($key)] = (preg_match('~char|text~', $field["type"]) || $val != "" ? adminer()->processInput($field, $val) : "NULL");
				$select[$key_idf] = $key;
			}
			$query_where = where($where, $fields);
			if (!driver()->update($table, $set, " WHERE $query_where", 0, " ")) { // no limit, the condition is unique
				$success = false;
				break 2;
			}
			$affected += connection()->affected_rows;
			// read the values back, the database can silently modify them, e.g. a date or a too long string
			$columns = array();
			foreach ($select as $key) {
				$columns[] = idf_escape($key);
			}
			$updated = driver()->select($table, $columns, array($query_where), $columns);
			$new_row = ($updated ? $updated->fetch_row() : array());
			$j = 0;
			foreach ($select as $key_idf => $key) {
				$field = $fields[$key];
				// the same stub as in print_select_result()
				$stub = array('type' => (preg_match('~binary~', $field["type"]) ? 'blob' : $field["type"]));
				$cells["val[$table_idf][$idf][$key_idf]"] = select_value(idx($new_row, $j++), "", $stub, null);
			}
		}
	}
	if ($begin && $success) {
		$success = driver()->commit();
	}
	queries_redirect(null, lang(181, $affected), $success);
	if ($begin && !$success) {
		driver()->rollback(); // after queries_redirect() to not overwrite error
	}
	// the values are sent only by sqlSave() so the response is always processed by JavaScript
	page_headers();
	page_messages($error);
	foreach ($cells as $name => $val) {
		echo "<div data-name='" . h($name) . "' hidden>$val</div>\n";
	}
	exit;
}

restart_session();
$history_all = &get_session("queries");
$history = &$history_all[DB];
if (!$error && $_POST["clear"]) {
	$history = array();
	redirect(remove_from_uri("history"));
}
stop_session();

$adminer_export = get_settings("adminer_import"); // match settings in select, not in dump
if ($_POST && $adminer_export) { //! delete on 2026-09-26
	save_settings($adminer_export, "adminer_import"); // drop HttpOnly set by older versions so that JS export can write the cookie
}

page_header((isset($_GET["import"]) ? lang(90) : lang(79)), $error);
$error_line = 0; // the line of the first error in the <textarea>, counted from 1

/** Get the line of an error in the <textarea>
* @param string $text the whole <textarea>
* @param int $offset the position of $query in $text
* @param int $line the line of the error in $query, 0 for the first line skipping the leading whitespace
* @return int counted from 1
*/
function query_error_line(string $text, int $offset, string $query, int $line): int {
	// substr() - substr_count() with the zero length warns in PHP < 8
	return substr_count(substr($text, 0, $offset), "\n") + ($line ?: substr_count(substr($query, 0, strspn($query, " \t\r\n")), "\n") + 1);
}

if (!$error && $_POST && !(isset($_GET["import"]) && adminer()->importProcess())) {
	$delimiter = driver()->delimiter;
	$fp = false;
	$filename = "";
	if (!isset($_GET["import"])) {
		$query = $_POST["query"];
	} elseif ($_POST["webfile"]) {
		$sql_file_path = adminer()->importServerPath();
		$sql_file_path = (file_exists($sql_file_path) ? $sql_file_path : "compress.zlib://$sql_file_path.gz");
		$filename = basename($sql_file_path);
		$fp = @fopen($sql_file_path, "rb");
		$query = ($fp ? fread($fp, 1e6) : false);
	} else {
		$query = get_file("sql_file", true, $delimiter);
		$filename = implode(", ", (array) $_FILES["sql_file"]["name"]);
	}

	if (is_string($query)) { // get_file() returns error as number, fread() as false
		if (($memory_limit = ini_bytes("memory_limit")) != "-1") {
			ini_set("memory_limit", max($memory_limit, strval(2 * strlen($query) + memory_get_usage() + 8e6))); // 2 - substr and trim, 8e6 - other variables
		}

		if ($query != "" && strlen($query) < 1e6) { // don't add big queries
			$q = $query . (preg_match("~$delimiter\\s*\$~", $query) ? "" : $delimiter); //! doesn't work with DELIMITER |
			if (!$history || first(end($history)) != $q) { // no repeated queries
				restart_session();
				$history[] = array($q, time()); //! add elapsed time
				set_session("queries", $history_all); // required because reference is unlinked by stop_session()
				stop_session();
			}
		}

		$offset = 0;
		$query_offset = 0; // the position of $query in the <textarea>
		$empty = true;
		$copy = false; // PostgreSQL COPY ... FROM stdin
		$meta = false; // psql \connect
		$connection2 = connect(); // connection for exploring indexes and EXPLAIN (to not replace FOUND_ROWS()) //! PDO - silent error
		if ($connection2 && DB != "") {
			$connection2->select_db(DB);
			if ($_GET["ns"] != "") {
				set_schema($_GET["ns"], $connection2);
			}
		}
		$commands = 0;
		$errors = array();
		$parse = '[\'"' . (JUSH == "sql" ? '`' : (JUSH == "sqlite" ? '`[' : (JUSH == "mssql" ? '[' : ''))) . ']|/\*|' . $line_comment . '|$' . (JUSH == "pgsql" ? '|\$([a-zA-Z]\w*)?\$' : '');
		$total_start = microtime(true);

		while ($query != "") {
			if (!$offset && preg_match("~^$space*+DELIMITER\\s+(\\S+)~i", $query, $match)) {
				$delimiter = preg_quote($match[1]);
				$query = substr($query, strlen($match[0]));
				$query_offset += strlen($match[0]);
			} elseif (!$offset && JUSH == 'pgsql' && preg_match("~^($space*+COPY\\s+)[^;]+\\s+FROM\\s+stdin;~i", $query, $match)) {
				$delimiter = "\n\\\\\\.\r?\n";
				$copy = true;
				$offset = strlen($match[0]);
			} elseif (!$offset && JUSH == 'pgsql' && preg_match("~^$space*+\\\\connect[ \t][^\n]*~", $query, $match)) { // psql meta-command ends at the end of line
				$delimiter = "\n";
				$meta = true;
				$offset = strlen($match[0]);
			} else {
				preg_match("($delimiter\\s*|$parse)", $query, $match, PREG_OFFSET_CAPTURE, $offset); // always matches
				list($found, $pos) = $match[0];
				if (!$found && $fp && !feof($fp)) {
					$query .= fread($fp, 1e5);
				} else {
					if (!$found && rtrim($query) == "") {
						break;
					}
					$offset = $pos + strlen($found);

					if ($found && !preg_match("(^$delimiter)", $found)) { // find matching quote or comment end
						$c_style_escapes = driver()->hasCStyleEscapes() || (JUSH == "pgsql" && ($pos > 0 && strtolower($query[$pos - 1]) == "e"));

						$pattern =
							($found == '/*' ? '\*/' :
							($found == '[' ? ']' :
							(preg_match("~^(?:$line_comment)~", $found) ? "\n" :
							preg_quote($found) . ($c_style_escapes ? '|\\\\.' : ''))))
						;

						while (preg_match("($pattern|\$)s", $query, $match, PREG_OFFSET_CAPTURE, $offset)) {
							$s = $match[0][0];
							if (!$s && $fp && !feof($fp)) {
								$query .= fread($fp, 1e5);
							} else {
								$offset = $match[0][1] + strlen($s);
								if (!$s || $s[0] != "\\") {
									break;
								}
							}
						}

					} else { // end of a query
						$q = substr($query, 0, $pos + ($copy ? 3 : 0)); // 3 - pass "\n\\." to PostgreSQL COPY
						$query = substr($query, $offset);
						$q_offset = $query_offset;
						$query_offset += $offset;
						$offset = 0;
						if ($copy || $meta) { // the COPY and meta-command delimiters are valid only for the single query
							$delimiter = driver()->delimiter;
							$copy = false;
							$meta = false;
						}
						$code = "<code class='jush-" . JUSH . "'>" . adminer()->sqlCommandQuery($q) . "</code>";
						if (preg_match("~^$space*+\$~", $q) && !preg_match('~/\*M?!~', $q)) { // non-executable comment
							echo ($_POST["only_errors"] ? "" : "<pre>$code</pre>\n");
							continue;
						}
						$empty = false;
						$commands++;
						$print = "<pre id='sql-$commands'>$code</pre>\n";
						if (JUSH == "sqlite" && preg_match($sqlite_attach, $q, $match) !== 0) {
							echo $print;
							echo "<p class='error'>" . lang(180, preg_match('~ATTACH~i', $match[1]) ? 'ATTACH' : 'VACUUM INTO') . "\n";
							$errors[] = " <a href='#sql-$commands'>$commands</a>";
							if (!$error_line && !isset($_GET["import"])) {
								$error_line = query_error_line($_POST["query"], $q_offset, $q, 0);
							}
							if ($_POST["error_stops"]) {
								break;
							}
						} else {
							if (!$_POST["only_errors"]) {
								echo $print;
								ob_flush();
								flush(); // can take a long time - show the running query
							}
							$start = microtime(true);
							//! don't allow changing of character_set_results, convert encoding of displayed query
							if (JUSH == "pgsql" && preg_match("~^$space*+\\\\connect\\s+(\"(?:[^\"]|\"\")+\"|[^\\s\";]+)\\s*;*\\s*\$~", $q, $match)) { // trailing semicolons are ignored like in psql
								$db = idf_unescape($match[1]);
								if (connection()->select_db($db)) {
									if ($connection2) {
										$connection2->select_db($db);
									}
									echo ($_POST["only_errors"] ? "" : "<p class='message'>" . lang(17) . ": " . h($db) . " <span class='time'>(" . format_time($start) . ")</span>\n");
									continue;
								}
								// the error set by select_db() is printed below
							} elseif (connection()->multi_query($q) && $connection2 && preg_match("~^$space*+USE\\b~i", $q)) {
								$connection2->query($q);
							}

							do {
								$result = connection()->store_result();

								if (connection()->error) {
									echo ($_POST["only_errors"] ? $print : "");
									echo "<p class='error'>" . lang(182) . (connection()->errno ? " (" . connection()->errno . ")" : "") . ": " . adminer()->error() . "\n";
									$errors[] = " <a href='#sql-$commands'>$commands</a>";
									if (!$error_line && !isset($_GET["import"])) {
										$error_line = query_error_line($_POST["query"], $q_offset, $q, driver()->errorLine($q));
									}
									if ($_POST["error_stops"]) {
										break 2;
									}

								} else {
									$link = ME . "sql=" . url_escape(trim($q));
									$time = " <span class='time'>(" . format_time($start) . ")</span>"
										// 100 - the expected length of the origin counted by sqlSubmit()
										. (strlen($link) < adminer()->sqlUrlLength() - 100 ? " <a href='" . h($link) . "'>" . lang(20) . "</a>" : "")
									;
									$affected = connection()->affected_rows; // getting warnings overwrites this
									$warnings = ($_POST["only_errors"] ? "" : driver()->warnings());
									$warnings_id = "warnings-$commands";
									if ($warnings) {
										$time .= ", <a href='#$warnings_id' class='toggle'>" . lang(62) . "</a>";
									}
									$explain = "";
									$explain_id = "explain-$commands";
									if (is_object($result)) {
										$limit = $_POST["limit"];
										$num_rows = $limit;
										$edit = !$_POST["only_errors"]; // the values can be modified only if the Save button is printed
										if ($edit) {
											// the result must be inside the form to send the modified values
											echo "<form method='post'>\n";
										}
										$orgtables = print_select_result($result, $connection2, array(), $num_rows, $edit);
										if (!$_POST["only_errors"]) {
											$num_rows = max($result->num_rows, $num_rows); // native num_rows holds the count before LIMIT
											echo "<p class='sql-footer'>" . ($num_rows ? ($limit && $num_rows > $limit ? lang(183, $limit) : "") . lang(184, $num_rows) : "");
											echo $time;
											if ($connection2 && preg_match("~^($space|\\()*+SELECT\\b~i", $q) && ($explain = adminer()->explain($connection2, $q, $orgtables)) != "") {
												echo ", <a href='#$explain_id' class='toggle'>Explain</a>";
											}
											if ($edit) { // at least one value can be modified
												// the button must precede the export button, the implicit submission uses the first one
												echo ", <input type='submit' name='save' value='" . lang(24) . "' class='jsonly' disabled"
													. " title='" . lang(185) . "'" . on('click', 'sqlSave', lang(27)) . ">"
												;
											}
											$id = "export-$commands";
											echo ", <a href='#$id' class='toggle'>" . lang(91) . "</a><span id='$id' class='hidden'>: "
												. html_select("output", adminer()->dumpOutput(), $adminer_export["output"]) . " "
												. html_select("format", adminer()->dumpFormat(), $adminer_export["format"])
												. input_hidden("query", $q)
												. "<input type='submit' name='export' value='" . lang(91) . "'"
												. ($limit ? "" : on('click', 'sqlExport')) . ">" // JS export requires all rows in the table
												. input_token() . "</span>\n"
												. "</form>\n"
											;
										}

									} else {
										if (preg_match("~^$space*+(CREATE|DROP|ALTER)$space++(DATABASE|SCHEMA)\\b~i", $q)) {
											restart_session();
											set_session("dbs", null); // clear cache
											stop_session();
										}
										if (!$_POST["only_errors"]) {
											echo "<p class='message' title='" . h(connection()->info) . "'>" . lang(186, $affected) . "$time\n";
										}
									}
									echo ($warnings ? "<div id='$warnings_id' class='hidden'>\n$warnings</div>\n" : "");
									echo ($explain != "" ? "<div id='$explain_id' class='hidden explain'>\n$explain</div>\n" : "");
								}

								$start = microtime(true);
							} while (connection()->next_result());
						}
					}

				}
			}
		}

		if ($empty) {
			echo "<p class='message'>" . lang(187) . "\n";
		} else {
			$in_transaction = connection()->inTransaction(); // ROLLBACK doesn't report whether it did anything
			driver()->rollback(); // an unfinished transaction would break the following queries (e.g. in the menu)
			if ($in_transaction) {
				echo "<pre><code class='jush-" . JUSH . "'>ROLLBACK" . (JUSH == "mssql" ? " TRANSACTION" : "") . " -- Adminer</code></pre>\n"; // print even with only_errors - the data was discarded
			}
			if ($_POST["only_errors"]) {
				echo "<p class='message'>" . ($filename != "" ? "<b>" . h($filename) . ":</b> " : "") . lang(188, $commands - count($errors));
				echo " <span class='time'>(" . format_time($total_start) . ")</span>\n";
			} elseif ($errors && $commands > 1) {
				echo "<p class='error'>" . lang(182) . ": " . implode("", $errors) . "\n";
			}
		}
		//! MS SQL - SET SHOWPLAN_ALL OFF

	} else {
		echo "<p class='error'>" . upload_error($query) . "\n";
	}
}
?>

<form method="post" enctype="multipart/form-data" id="form"<?php
$upload_progress = "";
if (!isset($_GET["import"])) {
	echo on('submit', 'sqlSubmit', remove_from_uri("sql|limit|error_stops|only_errors|history"), adminer()->sqlUrlLength());
} else {
	echo on_upload_progress($upload_progress);
}
?>>
<?php
$execute = "<input type='submit' value='" . lang(189) . "' title='Ctrl+Enter'>";
if (!isset($_GET["import"])) {
	$q = $_GET["sql"]; // overwrite $q from if ($_POST) to save memory
	if ($_POST) {
		$q = $_POST["query"];
	} elseif ($_GET["history"] == "all") {
		$q = $history;
	} elseif ($_GET["history"] != "") {
		$q = idx($history[$_GET["history"]], 0);
	}
	echo "<p>";
	textarea("query", $q, 20, 80, JUSH, $error_line, "title");
	echo ($_POST ? "" : script("qs('textarea').focus();"));
	echo "<p>";
	adminer()->sqlPrintAfter();
	echo "$execute\n";
	echo "<label>" . lang(190) . ": <input type='number' name='limit' class='size' value='" . h($_POST ? $_POST["limit"] : $_GET["limit"]) . "'></label>\n";

} else {
	$gz = (extension_loaded("zlib") ? "[.gz]" : "");
	echo "<fieldset><legend>" . lang(191) . "</legend><div>";
	echo ($upload_progress ? input_hidden(ini_get("session.upload_progress.name"), $upload_progress) : ""); // the field must precede the file field, https://www.php.net/session.upload-progress
	echo "<label for='sql-file'>SQL$gz</label>: " . file_input(" name='sql_file[]' id='sql-file' multiple", "\n$execute");
	echo ($upload_progress ? " <progress class='jsonly hidden' max='1' value='0'></progress>" : "");
	echo "</div></fieldset>\n";
	$importServerPath = adminer()->importServerPath();
	if ($importServerPath) {
		echo "<fieldset><legend>" . lang(192) . "</legend><div>";
		echo lang(193, "<code>" . h($importServerPath) . "$gz</code>");
		echo " <input type='submit' name='webfile' value='" . lang(194) . "'>";
		echo "</div></fieldset>\n";
	}
	adminer()->importPrint();
	echo "<p>";
}

echo checkbox("error_stops", 1, ($_POST ? $_POST["error_stops"] : isset($_GET["import"]) || $_GET["error_stops"]), lang(195)) . "\n";
echo checkbox("only_errors", 1, ($_POST ? $_POST["only_errors"] : isset($_GET["import"]) || $_GET["only_errors"]), lang(196)) . "\n";
echo input_token();

if (!isset($_GET["import"]) && $history) {
	print_fieldset("history", lang(197), $_GET["history"] != "");
	for ($val = end($history); $val; $val = prev($history)) { // not array_reverse() to save memory
		$key = key($history);
		list($q, $time, $elapsed) = $val;
		$id = "history-$key";
		echo '<div><a href="' . h(ME . "sql=&history=$key") . "\" class='hover' id='$id' aria-labelledby='$id $id-query'>" . lang(20) . "</a>"
			. " <span class='time' title='" . @date('Y-m-d', $time) . "'>" . @date("H:i:s", $time) . "</span>" // @ - time zone may be not set
			. " <code class='sql jush-" . JUSH . "' id='$id-query'>" . shorten_utf8(preg_replace('~\s+~', ' ', ltrim(preg_replace("~^(?:$line_comment).*~m", '', $q))), 80, "</code>")
			. ($elapsed ? " <span class='time'>($elapsed)</span>" : "")
			. "</div>\n"
		;
	}
	echo "<input type='submit' name='clear' value='" . lang(198) . "'>\n";
	echo "<a href='" . h(ME . "sql=&history=all") . "'>" . lang(199) . "</a>\n";
	echo "</div></fieldset>\n";
}
?>
</form>
<?php
} elseif (isset($_GET["edit"])) {
	?>
<?php
$TABLE = $_GET["edit"];
$fields = fields($TABLE);
// index.php routes here also from Select which prints the same form for the checked rows, so it serves four modes told apart by two independent conditions:
// $update - modify existing rows (Edit) instead of inserting a new one (Insert, Clone); isset($_GET["select"]) - the form can affect more than one row (Clone, Edit from Select)
$where = (isset($_GET["select"])
	? ($_POST["check"] && count($_POST["check"]) == 1 ? where_check($_POST["check"][0], $fields) : "")
	: where($_GET, $fields)
);
$update = (isset($_GET["select"]) ? $_POST["edit"] : $where);
foreach ($fields as $name => $field) {
	if ((!$update && !isset($field["privileges"]["insert"])) || adminer()->fieldName($field) == "") {
		unset($fields[$name]);
	}
}

if ($_POST && !$error && !isset($_GET["select"])) {
	$location = relative_uri((string) $_POST["referer"]); // the field is sent by the browser so it can point anywhere
	if ($_POST["insert"]) { // continue edit or insert
		//! it should redirect to Select if the values in ?where changed (handled only in JS)
		$location = ($update ? null : relative_uri());
	} elseif (!preg_match('~^.+&select=.+$~', $location)) {
		$location = ME . "select=" . url_escape($TABLE);
	}

	$indexes = indexes($TABLE);
	$unique_array = unique_array($_GET["where"], $indexes);
	$query_where = "\nWHERE $where";

	if (isset($_POST["delete"])) {
		queries_redirect(
			$location,
			lang(200),
			driver()->delete($TABLE, $query_where, $unique_array ? 0 : 1)
		);

	} else {
		$set = array();
		foreach ($fields as $name => $field) {
			$val = process_input($field);
			if ($val !== false && $val !== null) {
				$set[idf_escape($name)] = $val;
			}
		}

		if ($update) {
			if (!$set) {
				redirect($location);
			}
			queries_redirect(
				$location,
				lang(201),
				driver()->update($TABLE, $set, $query_where, $unique_array ? 0 : 1)
			);
			if (is_ajax()) {
				page_headers();
				page_messages($error);
				exit;
			}
		} else {
			$result = driver()->insert($TABLE, $set);
			$last_id = ($result ? last_id($result) : 0);
			queries_redirect($location, lang(202, ($last_id ? " $last_id" : "")), $result); //! link
		}
	}
}

$row = null;
$query = "";
$time = "";
if ($where) {
	$select = array();
	$select_print = array("*"); // the columns are listed only because of the privileges, printing * is shorter
	foreach ($fields as $name => $field) {
		if (isset($field["privileges"]["select"])) {
			$as = ($_POST["clone"] && $field["auto_increment"] ? "''" : convert_field($field));
			$column = ($as ? "$as AS " : "") . idf_escape($name);
			$select[] = $column;
			if ($as) {
				$select_print[] = $column; // * doesn't cover the conversions
			}
		}
	}
	$row = array();
	if (!support("table")) {
		$select = array("*");
		$select_print = $select;
	}
	if ($select) {
		$start = microtime(true);
		$result = driver()->select($TABLE, $select, array($where), $select, array(), (isset($_GET["select"]) ? 2 : 1));
		// only the column list is replaced, a single column is contained also in the condition
		$query = str_replace("SELECT " . implode(", ", $select), "SELECT " . implode(", ", $select_print), driver()->query);
		$time = format_time($start);
		if (!$result) {
			$error = adminer()->error();
		} else {
			$row = $result->fetch_assoc();
			if (!$row) { // MySQLi returns null
				$row = false;
			}
		}
		if (isset($_GET["select"]) && (!$row || $result->fetch_assoc())) { // $result->num_rows != 1 isn't available in all drivers
			$row = null;
		}
	}
}

if (!$fields && driver()->primary != "") {
	if (!$where) { // insert
		$result = driver()->select($TABLE, array("*"), array(), array("*"));
		$row = ($result ? $result->fetch_assoc() : false);
		if (!$row) {
			$row = array(driver()->primary => "");
		}
	}
	if ($row) {
		foreach ($row as $key => $val) {
			if (!$where) {
				$row[$key] = null;
			}
			$fields[$key] = array("field" => $key, "null" => ($key != driver()->primary), "auto_increment" => ($key == driver()->primary));
		}
	}
}

if ($_POST["save"]) {
	$post_fields = array();
	foreach ((array) $_POST["fields"] as $key => $val) {
		$post_fields[bracket_escape($key, true)] = $val;
	}
	$row = $post_fields + ($row ? $row : array());
}

edit_form($TABLE, $fields, $row, $update, $error, $query, $time);

} elseif (isset($_GET["create"])) {
	?>
<?php
/** Get referencable tables with single column primary key except self
* @return array<string, Field> [$table_name => $field]
*/
function referencable_primary(string $self): array {
	$return = array(); // table_name => field
	foreach (table_status('', true) as $table_name => $table) {
		if ($table_name != $self && !$table["dependent"] && fk_support($table)) {
			foreach (fields($table_name) as $field) {
				if ($field["primary"]) {
					if ($return[$table_name]) { // multi column primary key
						unset($return[$table_name]);
						break;
					}
					$return[$table_name] = $field;
				}
			}
		}
	}
	return $return;
}

$TABLE = $_GET["create"];
$partition_by = driver()->partitionBy;
$partitions_info = ($partition_by && $TABLE != "" ? driver()->partitionsInfo($TABLE) : array());

$referencable_primary = referencable_primary($TABLE);
$foreign_keys = array();
foreach ($referencable_primary as $table_name => $field) {
	$foreign_keys[str_replace("`", "``", $table_name) . "`" . str_replace("`", "``", $field["field"])] = $table_name; // not idf_escape() - used in JS
}

$orig_fields = array();
$table_status = array();
$not_found = false;
if ($TABLE != "") {
	$orig_fields = fields($TABLE);
	$table_status = table_status1($TABLE);
	$not_found = (count($table_status) < 2); // there's only the Name field
}
$alterable = ($TABLE == "" || driver()->supportsAlterTable($table_status)); // e.g. a virtual table can be only renamed and dropped

$row = $_POST;
$row["fields"] = (array) $row["fields"];
if ($row["auto_increment_col"]) {
	$row["fields"][$row["auto_increment_col"]]["auto_increment"] = true;
}

if ($_POST && !$error) {
	save_settings(array("comments" => $_POST["comments"], "defaults" => $_POST["defaults"]));
}

if ($_POST && !process_fields($row["fields"]) && !$error) {
	if ($_POST["drop"]) {
		queries_redirect(substr(ME, 0, -1), lang(203), drop_tables(array($TABLE)));
	} else {
		$fields = array();
		$all_fields = array();
		$use_all_fields = false;
		$foreign = array();
		$orig_field = reset($orig_fields);
		$after = " FIRST";

		foreach ($row["fields"] as $field) {
			$foreign_key = $foreign_keys[$field["type"]];
			$type_field = ($foreign_key !== null ? $referencable_primary[$foreign_key] : $field); //! can collide with user defined type
			if ($field["field"] != "") {
				if (!$field["generated"]) {
					$field["default"] = null;
				}
				$field["default_sql"] = ($field["generated"] == "DEFAULT SQL");
				$process_field = process_field($field, $type_field);
				$all_fields[] = array($field["orig"], $process_field, $after);
				if (!$orig_field || $process_field !== process_field($orig_field, $orig_field)) {
					$fields[] = array($field["orig"], $process_field, $after);
					if ($field["orig"] != "" || $after || (JUSH == "sqlite" && $field["comment"] != "")) { // SQLite can't add a column with a comment
						$use_all_fields = true;
					}
				}
				if ($foreign_key !== null) {
					$foreign[idf_escape($field["field"])] = ($TABLE != "" && JUSH != "sqlite" ? "ADD" : " ") . format_foreign_key(array(
						'table' => $foreign_keys[$field["type"]],
						'source' => array($field["field"]),
						'target' => array($type_field["field"]),
						'on_delete' => $field["on_delete"],
					), object_name("FOREIGN", trim($row["name"]), array($field["field"])));
				}
				$after = " AFTER " . idf_escape($field["field"]);
			} elseif ($field["orig"] != "") {
				$use_all_fields = true;
				$fields[] = array($field["orig"]);
			}
			if ($field["orig"] != "") {
				$orig_field = next($orig_fields);
				if (!$orig_field) {
					$after = "";
				}
			}
		}

		$partitioning = array();
		if (in_array($row["partition_by"], $partition_by)) {
			foreach ($row as $key => $val) {
				if (preg_match('~^partition~', $key)) {
					$partitioning[$key] = $val;
				}
			}
			foreach ($partitioning["partition_names"] as $key => $name) {
				if ($name == "") {
					unset($partitioning["partition_names"][$key]);
					unset($partitioning["partition_values"][$key]);
				}
			}
			$partitioning["partition_names"] = array_values($partitioning["partition_names"]);
			$partitioning["partition_values"] = array_values($partitioning["partition_values"]);
			if ($partitioning == $partitions_info) {
				$partitioning = array();
			}
		} elseif (preg_match("~partitioned~", $table_status["Create_options"])) {
			$partitioning = null;
		}

		$message = lang(204);
		if ($TABLE == "") {
			cookie("adminer_engine", $row["Engine"]);
			$message = lang(205);
		}
		$name = trim($row["name"]);

		$location = ME . (support("table") ? "table=" : "select=") . url_escape($name);
		$comment = ($row["Comment"] != $table_status["Comment"] ? $row["Comment"] : null);
		$engine = ($row["Engine"] && $row["Engine"] != $table_status["Engine"] ? $row["Engine"] : "");
		$result = alter_table(
			$TABLE,
			$name,
			(JUSH == "sqlite" && ($use_all_fields || $foreign || $comment !== null || $engine) ? $all_fields : $fields), // SQLite recreates the table
			$foreign,
			$comment,
			$engine,
			($row["Collation"] && $row["Collation"] != $table_status["Collation"] ? $row["Collation"] : ""),
			($row["Auto_increment"] != "" ? number($row["Auto_increment"]) : ""),
			$partitioning
		);
		// a driver performing the change outside queries() records nothing, so also require the form to carry no change
		if ($result && !Queries::$queries && $TABLE != "" && !$fields && !$foreign) {
			redirect($location); // nothing was changed
		}
		queries_redirect($location, $message, $result);
	}
}

$statement = ($TABLE != "" ? "alter" : "create");
page_header(($TABLE != "" ? lang(60) : lang(92)), $error, array("table" => $TABLE), h($TABLE), $not_found, doc_link(array(
	'sql' => "$statement-table.html",
	'mariadb' => ($TABLE != "" ? "$statement-table" : ""), // alter-table/ redirects to a search
	'pgsql' => "sql-$statement" . "table.html",
	'cockroach' => "$statement-table",
	'mssql' => "t-sql/statements/$statement-table-transact-sql",
	'sqlite' => "lang_{$statement}table.html",
	'oracle' => "sqlrf/" . strtoupper($statement) . "-TABLE.html",
)));

if (!$_POST) {
	$types = driver()->types();
	$row = array(
		"Engine" => $_COOKIE["adminer_engine"],
		"fields" => array(array("field" => "", "type" => (isset($types["int"]) ? "int" : (isset($types["integer"]) ? "integer" : "")), "on_update" => "")),
		"partition_names" => array(""),
	);

	if ($TABLE != "") {
		$row = $table_status;
		$row["name"] = $TABLE;
		$row["fields"] = array();
		if (!$_GET["auto_increment"]) { // don't prefill by original Auto_increment for the sake of performance and not reusing deleted ids
			$row["Auto_increment"] = "";
		}
		foreach ($orig_fields as $field) {
			if ($field["generated"]) {
				$field["default"] = ltrim($field["default"]);
			}
			$field["generated"] = $field["generated"] ?: (isset($field["default"]) ? ($field["default_sql"] ? "DEFAULT SQL" : "DEFAULT") : "");
			$row["fields"][] = $field;
		}

		if ($partition_by) {
			$row += $partitions_info;
			$row["partition_names"][] = "";
			$row["partition_values"][] = "";
		}
	}
}

$collations = flat_collations();
$engines = driver()->engines();
// case of engine may differ
foreach ($engines as $engine) {
	if (!strcasecmp($engine, $row["Engine"])) {
		$row["Engine"] = $engine;
		break;
	}
}

$max_columns = max_input_vars(13, 20); // 13 - the maximum number of inputs per column, 20 - the other inputs
if ($max_columns) {
	// the message is printed also if the number of columns is fine, JavaScript displays it after adding more columns
	$hidden = (count($row["fields"]) > $max_columns ? "" : " hidden");
	echo "<p" . ($hidden ? " id='max-fields' data-columns='$max_columns'" : "") . " class='error$hidden'>" . max_input_vars_error() . "\n";
}
?>

<form method="post" id="form">
<p>
<?php
if (support("columns") || $TABLE == "") {
	echo lang(206) . ": <input name='name'" . ($TABLE == "" && !$_POST ? " autofocus" : "") . " data-maxlength='64' value='" . h($row["name"]) . "' autocapitalize='off'>\n";
	echo (!$alterable ? h($table_status["Engine"]) . "\n" : ($engines
		? html_select("Engine", array("" => "(" . lang(207) . ")") + $engines, $row["Engine"], on('change', 'helpClose') . on_help_value()) . "\n"
		: ""
	));
	if ($collations) {
		echo "<datalist id='collations'>" . optionlist($collations) . "</datalist>\n";
		echo (preg_match("~sqlite|mssql~", JUSH) ? "" : "<input list='collations' name='Collation' value='" . h($row["Collation"]) . "' placeholder='(" . lang(133) . ")'>\n");
	}
	echo "<input type='submit' value='" . lang(24) . "'>\n";
}

if (support("columns") && $alterable) {
	echo "<div class='scrollable'>\n";
	echo "<table id='edit-fields' class='nowrap'>\n";
	edit_fields($row["fields"], $collations, "TABLE", $foreign_keys);
	echo "</table>\n";
	echo script("editFields();");
	echo "</div>\n<p>\n";
	echo lang(67) . ": <input type='number' name='Auto_increment' class='size' value='" . h($row["Auto_increment"]) . "'>\n";
	echo checkbox("defaults", 1, ($_POST ? $_POST["defaults"] : get_setting("defaults")), lang(208), on('click', 'columnShowClick', 6), "jsonly");
	$comments = ($_POST ? $_POST["comments"] : get_setting("comments"));
	if (support("comment")) {
		echo checkbox("comments", 1, $comments, lang(66), on('click', 'editingCommentsClick', true), "jsonly") . ' ';
		$attrs = " name='Comment' data-maxlength='" . (min_version(5.5) ? 2048 : 60) . "'" . ($comments ? "" : " class='hidden'");
		echo adminer()->commentInput('TABLE', $attrs, $row["Comment"]);
	}
	?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php } ?>

<?php if ($TABLE != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $TABLE)); ?>>
<?php } ?>
<?php
if ($partition_by && (JUSH == 'sql' || $TABLE == "")) {
	$partition_table = preg_match('~RANGE|LIST~', $row["partition_by"]);
	print_fieldset("partition", lang(210), $row["partition_by"]);
	echo "<p>" . html_select("partition_by", array_merge(array(""), $partition_by), $row["partition_by"], on('change', 'partitionByChange') . on_help_value('.', 'PARTITION BY $&')) . "\n";
	echo "(<input name='partition' value='" . h($row["partition"]) . "'>)\n";
	echo lang(211) . ": <input type='number' name='partitions' class='size" . ($partition_table || !$row["partition_by"] ? " hidden" : "") . "' value='" . h($row["partitions"]) . "'>\n";
	echo "<table id='partition-table'" . ($partition_table ? "" : " class='hidden'") . ">\n";
	echo "<thead><tr><th>" . lang(212) . "<th>" . lang(213) . "<tbody>\n";
	foreach ($row["partition_names"] as $key => $val) {
		echo '<tr>';
		echo '<td><input name="partition_names[]" value="' . h($val) . '" autocapitalize="off"'
			. ($key == count($row["partition_names"]) - 1 ? on('input', 'partitionNameChange') : '') . '>';
		echo '<td><input name="partition_values[]" value="' . h(idx($row["partition_values"], $key)) . '">';
	}
	echo "</table>\n</div></fieldset>\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["indexes"])) {
	?>
<?php
$TABLE = $_GET["indexes"];
$index_types = array("PRIMARY", "UNIQUE", "INDEX");
$table_status = table_status1($TABLE, true);
$index_algorithms = driver()->indexAlgorithms($table_status);
if (preg_match('~MyISAM|M?aria' . (min_version(5.6, '10.0.5') ? '|InnoDB' : '') . '~i', $table_status["Engine"])) {
	$index_types[] = "FULLTEXT";
}
if (preg_match('~MyISAM|M?aria' . (min_version(5.7, '10.2.2') ? '|InnoDB' : '') . '~i', $table_status["Engine"])) {
	$index_types[] = "SPATIAL";
}
if (min_version('', 11.7) && preg_match('~MyISAM|InnoDB~i', $table_status["Engine"])) {
	$index_types[] = "VECTOR";
}
$indexes = indexes($TABLE);
$fields = fields($TABLE);
$primary = array();
if (JUSH == "mongo") { // doesn't support primary key
	$primary = $indexes["_id_"];
	unset($index_types[0]);
	unset($indexes["_id_"]);
}
$row = $_POST;
if ($row) {
	save_settings(array("index_options" => $row["options"]));
}
if ($_POST && !$error && !$_POST["add"] && !$_POST["drop_col"]) {
	$alter = array();
	foreach ($row["indexes"] as $index) {
		$name = $index["name"];
		if (in_array($index["type"], $index_types)) {
			$columns = array();
			$lengths = array();
			$descs = array();
			$opclasses = array();
			$index_condition = (support("partial_indexes") ? $index["partial"] : "");
			$index_algorithm = (in_array($index["algorithm"], $index_algorithms) ? $index["algorithm"] : "");
			$set = array();
			ksort($index["columns"]);
			foreach ($index["columns"] as $key => $column) {
				if ($column != "") {
					$length = idx($index["lengths"], $key);
					$desc = idx($index["descs"], $key);
					$opclass = idx($index["opclasses"], $key);
					$set[] = ($fields[$column] ? idf_escape($column) : $column) . ($length ? "(" . (+$length) . ")" : "") . ($opclass != "" ? " " . idf_escape($opclass) : "") . ($desc ? " DESC" : "");
					$columns[] = $column;
					$lengths[] = ($length ?: null);
					$descs[] = $desc;
					$opclasses[] = "$opclass";
				}
			}

			$existing = $indexes[$name];
			if ($existing) {
				ksort($existing["columns"]);
				ksort($existing["lengths"]);
				ksort($existing["descs"]);
				if (
					$index["type"] == $existing["type"]
					&& array_values($existing["columns"]) === $columns
					&& (!$existing["lengths"] || array_values($existing["lengths"]) === $lengths)
					&& array_values($existing["descs"]) === $descs
					&& (!$existing["opclasses"] || array_values($existing["opclasses"]) === $opclasses)
					&& $existing["partial"] == $index_condition
					&& (!$index_algorithms || $existing["algorithm"] == $index_algorithm)
					&& !$existing["invalid"] // saving an invalid index recreates it
				) {
					// skip existing index
					unset($indexes[$name]);
					continue;
				}
			}
			if ($columns) {
				$alter[] = array($index["type"], $name, $set, $index_algorithm, $index_condition);
			}
		}
	}

	// drop removed indexes
	foreach ($indexes as $name => $existing) {
		$alter[] = array($existing["type"], $name, "DROP");
	}
	if (!$alter) {
		redirect(ME . "table=" . url_escape($TABLE));
	}
	queries_redirect(ME . "table=" . url_escape($TABLE), lang(214), alter_indexes($TABLE, $alter));
}

page_header(lang(161), $error, array("table" => $TABLE), h($TABLE), false, doc_link(array(
	'sql' => "create-index.html",
	'pgsql' => "sql-createindex.html",
	'cockroach' => "create-index",
	'mssql' => "t-sql/statements/create-index-transact-sql",
	'sqlite' => "lang_createindex.html",
	'oracle' => "sqlrf/CREATE-INDEX.html",
)));

$fields_keys = array_keys($fields);
if ($_POST["add"]) {
	foreach ($row["indexes"] as $key => $index) {
		if ($index["columns"][count($index["columns"])] != "") {
			$row["indexes"][$key]["columns"][] = "";
		}
	}
	$index = end($row["indexes"]);
	if ($index["type"] || array_filter($index["columns"], 'strlen')) {
		$row["indexes"][] = array("columns" => array(1 => ""));
	}
}
if (!$row) {
	foreach ($indexes as $key => $index) {
		$indexes[$key]["name"] = $key;
		$indexes[$key]["columns"][] = "";
	}
	$indexes[] = array("columns" => array(1 => ""));
	$row["indexes"] = $indexes;
}
$lengths = (JUSH == "sql" || JUSH == "mssql");
$opclasses = driver()->indexOpclasses();
$show_options = ($_POST ? $_POST["options"] : get_setting("index_options"));
$name_patterns = array();
foreach ($index_types as $type) {
	$name_patterns[$type] = str_replace("{table}", $TABLE, adminer()->namePattern($type));
}
?>

<form method="post">
<div class="scrollable">
<table class="nowrap odds">
<thead><tr>
<th id="label-type"><?php echo lang(215); ?>
<?php
$idxopts = " class='idxopts" . ($show_options ? "" : " hidden") . "'";
if ($index_algorithms) {
	echo "<th id='label-algorithm'$idxopts>" . lang(216) . doc_link(array(
		'sql' => 'create-index.html#create-index-storage-engine-index-types',
		'mariadb' => 'storage-engine-index-types/',
		'pgsql' => 'indexes-types.html',
		'cockroach' => 'create-index#parameters',
	));
}
?>
<th><input type="submit" hidden><?php
echo lang(217) . ($lengths ? "<span$idxopts> (" . lang(218) . ")</span>" : "");
if ($lengths || support("descidx")) {
	echo checkbox("options", 1, $show_options, lang(139), on('click', 'indexOptionsShow'), "jsonly") . "\n";
}
?>
<th id="label-name"><?php echo lang(219); ?>
<?php
if (support("partial_indexes")) {
	echo "<th id='label-condition'$idxopts>" . lang(220);
}
?>
<td><noscript><?php echo icon("plus", "add[0]", "+", lang(140)); ?></noscript>
<tbody>
<?php
if ($primary) {
	echo "<tr><td>PRIMARY<td>";
	foreach ($primary["columns"] as $key => $column) {
		echo select_input(" disabled", array_combine($fields_keys, $fields_keys), $column);
		echo "<label><input disabled type='checkbox'>" . lang(74) . "</label> ";
	}
	echo "<td><td>\n";
}
$j = 1;
foreach ($row["indexes"] as $index) {
	if (!$_POST["drop_col"] || $j != key($_POST["drop_col"])) {
		echo "<tr><td>" . html_select("indexes[$j][type]", array(-1 => "") + $index_types, $index["type"], on('change', 'indexesChangeType', $name_patterns), "label-type");

		if ($index_algorithms) {
			echo "<td$idxopts>" . html_select("indexes[$j][algorithm]", array_merge(array(""), $index_algorithms), $index['algorithm'], "", "label-algorithm");
		}

		echo "<td>";
		ksort($index["columns"]);
		$i = 1;
		foreach ($index["columns"] as $key => $column) {
			echo "<span>" . select_input(
				" name='indexes[$j][columns][$i]' title='" . lang(64) . "'"
					. on('change', 'indexesChangeColumn', $name_patterns),
				($fields && ($column == "" || $fields[$column]) ? array_combine($fields_keys, $fields_keys) : array()),
				$column
			);
			echo " <span$idxopts>";
			echo ($lengths ? "<input type='number' name='indexes[$j][lengths][$i]' class='size' value='" . h(idx($index["lengths"], $key)) . "' title='" . lang(138) . "'>" : "");
			if ($opclasses) {
				$opclass = idx($index["opclasses"], $key);
				echo html_select(
					"indexes[$j][opclasses][$i]",
					array("" => "(" . lang(221) . ")") + array_combine($opclasses, $opclasses) + ($opclass != "" ? array($opclass => $opclass) : array()),
					$opclass
				);
				echo doc_link(array('pgsql' => 'indexes-opclass.html'));
			}
			echo (support("descidx") ? checkbox("indexes[$j][descs][$i]", 1, idx($index["descs"], $key), lang(74)) : "");
			echo "<br>";
			echo "</span></span>";
			$i++;
		}

		echo "<td><input name='indexes[$j][name]' value='" . h($index["name"]) . "' autocapitalize='off' aria-labelledby='label-name'>\n";
		if (support("partial_indexes")) {
			echo "<td$idxopts><input name='indexes[$j][partial]' value='" . h($index["partial"]) . "' autocapitalize='off' aria-labelledby='label-condition'>\n";
		}
		echo "<td>" . icon("cross", "drop_col[$j]", "x", lang(142), on('click', 'editingRemoveRow', 'indexes$1[type]'));
		echo (idx($indexes[$index["name"]], "invalid") ? " <span class='error'>INVALID</span>" : ""); // rows from $_POST don't carry the flag
		echo "\n";
	}
	$j++;
}
?>
</table>
</div>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php
if (support("concurrent_indexes")) {
	echo checkbox("concurrently", 1, $_POST["concurrently"], "concurrently") . doc_link(array('pgsql' => 'sql-createindex.html#SQL-CREATEINDEX-CONCURRENTLY')) . "\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["database"])) {
	?>
<?php
$row = $_POST;

if ($_POST && !$error && !$_POST["add"]) {
	$name = trim($row["name"]);
	if ($_POST["drop"]) {
		$_GET["db"] = ""; // to save in global history
		queries_redirect(remove_from_uri("db|database"), lang(222), drop_databases(array(DB)));
	} elseif ($name !== DB) {
		// create or rename database
		if (DB != "") {
			$_GET["db"] = $name;
			queries_redirect(preg_replace('~&db=[^&]*~', '', ME) . "db=" . url_escape($name), lang(223), rename_database($name, (string) $row["collation"]));
		} else {
			$databases = explode("\n", str_replace("\r", "", $name));
			$success = true;
			$last = "";
			foreach ($databases as $db) {
				if (count($databases) == 1 || $db != "") { // ignore empty lines but always try to create single database
					if (!create_database($db, (string) $row["collation"])) {
						$success = false;
					}
					$last = $db;
				}
			}
			restart_session();
			set_session("dbs", null);
			queries_redirect(preg_replace('~&db=[^&]*~', '', ME) . "db=" . url_escape($last), lang(224), $success);
		}
	} else {
		// alter database
		if (!$row["collation"]) {
			redirect(substr(ME, 0, -1));
		}
		query_redirect(
			"ALTER DATABASE " . idf_escape($name) . (preg_match('~^[a-z0-9_]+$~i', $row["collation"]) ? " COLLATE $row[collation]" : ""),
			substr(ME, 0, -1),
			lang(225)
		);
	}
}

$statement = (DB != "" ? "alter" : "create");
page_header(DB != "" ? lang(82) : lang(146), $error, array(), h(DB), false, doc_link(array(
	'sql' => "$statement-database.html",
	'mariadb' => (DB != "" ? "" : "$statement-database"), // create-database/ redirects to a search
	'pgsql' => "sql-$statement" . "database.html",
	'cockroach' => "$statement-database",
	'mssql' => "t-sql/statements/$statement-database-transact-sql",
	'oracle' => "sqlrf/" . strtoupper($statement) . "-USER.html", // a database is a user
)));

$collations = collations();
$name = DB;
if ($_POST) {
	$name = $row["name"];
} elseif (DB != "") {
	$row["collation"] = db_collation(DB, $collations);
} elseif (JUSH == "sql") {
	// propose database name with limited privileges
	foreach (get_vals("SHOW GRANTS") as $grant) {
		if (preg_match('~ ON (`(([^\\\\`]|``|\\\\.)*)%`\.\*)?~', $grant, $match) && $match[1]) {
			$name = stripcslashes(idf_unescape("`$match[2]`"));
			break;
		}
	}
}
?>

<form method="post">
<p>
<?php
echo ($_POST["add"] || strpos($name, "\n")
	? "<textarea autofocus name='name' rows='10' cols='40'>\n" . h($name) . '</textarea><br>' // \n to preserve the leading newline
	: '<input name="name" autofocus value="' . h($name) . '" data-maxlength="64" autocapitalize="off">'
) . "\n";
echo ($collations ? "<datalist id='collations'>" . optionlist(flat_collations()) . "</datalist>"
	. "<input list='collations' name='collation' value='" . h($row["collation"]) . "' placeholder='(" . lang(133) . ")'>" . doc_link(array(
	'sql' => "charset-charsets.html",
	'mariadb' => "supported-character-sets-and-collations/",
	'mssql' => "relational-databases/system-functions/sys-fn-helpcollations-transact-sql",
)) : "") . "\n";
?>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php
if (DB != "") {
	echo "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm(lang(209, DB)) . ">\n";
} elseif (!$_POST["add"] && $_GET["db"] == "") {
	echo icon("plus", "add[0]", "+", lang(140)) . "\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["scheme"])) {
	?>
<?php
$row = $_POST;
$comment = (support("comment") && $_GET["ns"] != "" ? schema_comment($_GET["ns"]) : "");

if ($_POST && !$error) {
	$link = preg_replace('~&ns=[^&]*~', '', ME) . "ns=";
	if ($_POST["drop"]) {
		query_redirect("DROP SCHEMA " . idf_escape($_GET["ns"]), $link, lang(226));
	} else {
		$name = trim($row["name"]);
		$link .= url_escape($name);
		$new_comment = (support("comment") ? $row["comment"] : $comment);
		$result = true;
		$message = lang(227);
		if ($_GET["ns"] == "") {
			$result = queries("CREATE SCHEMA " . idf_escape($name));
			$message = lang(228);
		} elseif ($_GET["ns"] != $name) {
			$result = queries("ALTER SCHEMA " . idf_escape($_GET["ns"]) . " RENAME TO " . idf_escape($name)); //! sp_rename in MS SQL
		} elseif ($new_comment === $comment) {
			redirect($link);
		}
		if ($result && $new_comment !== $comment) {
			$result = set_schema_comment($name, $new_comment);
		}
		queries_redirect($link, $message, $result);
	}
}

$statement = ($_GET["ns"] != "" ? "alter" : "create");
page_header($_GET["ns"] != "" ? lang(83) : lang(84), $error, array(), "", false, doc_link(array(
	'pgsql' => "sql-$statement" . "schema.html",
	'cockroach' => "$statement-schema",
	'mssql' => "t-sql/statements/create-schema-transact-sql", // ALTER SCHEMA only transfers objects
)));

if (!$row) {
	$row["name"] = $_GET["ns"];
	$row["comment"] = $comment;
}
?>

<form method="post">
<p><input name="name" autofocus value="<?php echo h($row["name"]); ?>" autocapitalize="off">
<input type='submit' value='<?php echo lang(24); ?>'>
<?php
if ($_GET["ns"] != "") {
	echo "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm(lang(209, $_GET["ns"])) . ">\n";
}
echo (support("comment") ? "<p>" . lang(66) . ": " . adminer()->commentInput('SCHEMA', " name='comment'", $row["comment"]) . "\n" : "");
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["call"])) {
	?>
<?php
$PROCEDURE = ($_GET["name"] ?: $_GET["call"]);
$routine_type = (isset($_GET["callf"]) ? "FUNCTION" : "PROCEDURE");
$routine = routine($_GET["call"], $routine_type);
$is_trigger = (idx($routine["returns"], "type") == "trigger"); // PostgreSQL calls a trigger function only from a trigger

page_header(($is_trigger ? lang(169) : lang(229)) . ": " . h($PROCEDURE), $error, "#routines", "", !$routine, (isset($_GET["callf"]) ? "" : doc_link(array( // a function is called by SELECT
	'sql' => "call.html",
	'pgsql' => "sql-call.html",
	'cockroach' => "call",
	'mssql' => "t-sql/language-elements/execute-transact-sql",
))));

$in = array();
$out = array();
foreach ($routine["fields"] as $i => $field) {
	if (substr($field["inout"], -3) == "OUT" && JUSH == 'sql') {
		$out[$i] = "@" . idf_escape($field["field"]) . " AS " . idf_escape($field["field"]);
	}
	if (!$field["inout"] || preg_match('~^(IN|OUTPUT)~', $field["inout"])) { // T-SQL accepts a constant for an OUTPUT parameter, it only doesn't return the value
		$in[] = $i;
	}
}

if (!$error && $_POST) {
	$call = array();
	foreach ($routine["fields"] as $key => $field) {
		$val = "";
		if (in_array($key, $in)) {
			$val = process_input($field);
			if ($val === false) {
				$val = "''";
			}
			if (isset($out[$key])) {
				connection()->query("SET @" . idf_escape($field["field"]) . " = $val");
			}
		}
		if (isset($out[$key])) {
			$call[] = "@" . idf_escape($field["field"]);
		} elseif (in_array($key, $in)) {
			$call[] = $val;
		}
	}

	$args = implode(", ", $call);
	$query = (isset($_GET["callf"]) || JUSH != "mssql"
		? (isset($_GET["callf"]) ? "SELECT " : "CALL ") . (idx($routine["returns"], "type") == "record" ? "* FROM " : "") . table($PROCEDURE) . "($args)"
		: "EXEC " . table($PROCEDURE) . ($args != "" ? " $args" : "") // T-SQL calls a procedure by EXEC without parentheses
	);
	$start = microtime(true);
	$result = connection()->multi_query($query);
	$affected = connection()->affected_rows; // getting warnings overwrites this
	echo adminer()->selectQuery($query, $start, !$result);

	if (!$result) {
		echo "<p class='error'>" . adminer()->error() . "\n";
	} else {
		$connection2 = connect();
		if ($connection2) {
			$connection2->select_db(DB);
		}

		do {
			$result = connection()->store_result();
			if (is_object($result)) {
				print_select_result($result, $connection2);
			} else {
				echo "<p class='message'>" . lang(230, $affected)
					. " <span class='time'>" . @date("H:i:s") . "</span>\n" // @ - time zone may be not set
				;
			}
		} while (connection()->next_result());

		if ($out) {
			print_select_result(connection()->query("SELECT " . implode(", ", $out)));
		}
	}
}

if ($is_trigger) {
	$triggers = driver()->routineTriggers($_GET["call"]);
	if ($triggers) {
		echo "<table>\n";
		foreach ($triggers as $i => $row) {
			$id = "trigger-$i";
			$link = preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($row["ns"]), ME);
			echo "<tr><th id='$id'>" . h($row["trigger"])
				. "<td><a href='" . h($link . "table=" . url_escape($row["table"]) . "#triggers") . "'>"
				. ($row["ns"] != $_GET["ns"] ? "<b>" . h($row["ns"]) . "</b>." : "") . h($row["table"]) . "</a>"
				. "<td class='hover'><a href='" . h($link . "trigger=" . url_escape($row["table"]) . "&name=" . url_escape($row["trigger"])) . "'"
				. " id='$id-alter' aria-labelledby='$id-alter $id'>" . lang(165) . "</a>\n"
			;
		}
		echo "</table>\n";
	}

} else {
?>
<form method="post">
<?php
if ($in) {
	echo "<table class='layout'>\n";
	foreach ($in as $key) {
		$field = $routine["fields"][$key];
		$name = $field["field"];
		echo "<tr><th id='label-field-$key'>" . adminer()->fieldName($field);
		$value = idx($_POST["fields"], $name);
		$function = idx($_POST["function"], $name, "");
		if ($value != "") {
			if ($field["type"] == "set") {
				$value = implode(",", $value);
			}
		}
		$default = $field["default"];
		if (!$_POST && $default != "") { // the default is an SQL expression, a literal is offered as a value
			$cast = '(:::?[\w ]+)?'; // ::type - PostgreSQL, :::type - CockroachDB
			if (preg_match("~^N?('(?:[^'\\\\]|'')*')$cast\$~", $default, $match)) { // a backslash may escape in MySQL
				$value = idf_unescape($match[1]);
			} elseif (preg_match("~^([-+]?[\\d.]+)$cast\$~", $default, $match)) {
				$value = $match[1];
			} elseif (preg_match("~^NULL$cast\$~i", $default)) {
				$function = "NULL";
			} else {
				$value = $default;
				$function = "SQL";
			}
		}
		input($field, $value, $function, false, false, "label-field-$key"); // param name can be empty
		echo "\n";
	}
	echo "</table>\n";
}
?>
<p>
<input type='submit' value='<?php echo lang(229); ?>'>
<?php echo input_token(); ?>
</form>
<?php } ?>

<?php echo adminer()->commentValue($routine_type, $routine['comment']); ?>
<?php
} elseif (isset($_GET["foreign"])) {
	?>
<?php
$TABLE = $_GET["foreign"];
$name = $_GET["name"];
$row = $_POST;

if ($_POST && !$error && !$_POST["add"] && !$_POST["change"] && !$_POST["change-js"]) {
	if (!$_POST["drop"]) {
		$row["source"] = array_filter($row["source"], 'strlen');
		ksort($row["source"]); // enforce input order
		$target = array();
		foreach ($row["source"] as $key => $val) {
			$target[$key] = $row["target"][$key];
		}
		$row["target"] = $target;
	}

	$begin = false;
	if (JUSH == "sqlite") {
		$result = recreate_table($TABLE, $TABLE, array(), array(), array(" $name" => ($row["drop"] ? "" : " " . format_foreign_key($row))));
	} else {
		$constraint = $row["constraint"];
		$alter = "ALTER TABLE " . table($TABLE);
		$drop = "$alter DROP " . (JUSH == "sql" ? "FOREIGN KEY " : "CONSTRAINT ") . idf_escape($name ?: '');
		if ($row["drop"]) {
			$result = queries($drop);
		} else {
			$add = " ADD" . format_foreign_key($row, $constraint);
			if ($name == "") {
				$result = queries($alter . $add);
			} elseif (JUSH == "pgsql" || (JUSH == "sql" && $constraint != $name)) {
				// one statement keeps the original key if creating the new one fails; MySQL can't reuse its name in it
				$result = queries("$drop,$add");
			} else {
				$begin = support("transaction_ddl") && driver()->begin();
				// without a transaction, a failed attempt may have dropped the original key already
				$result = ($begin || idx(foreign_keys($TABLE), $name) ? queries($drop) : true)
					&& queries($alter . $add)
					&& (!$begin || driver()->commit())
				;
			}
		}
	}
	queries_redirect(
		ME . "table=" . url_escape($TABLE),
		($row["drop"] ? lang(231) : ($name != "" ? lang(232) : lang(233))),
		$result
	);
	if ($begin) {
		driver()->rollback(); // after queries_redirect() to not overwrite error
	}
	if (!$row["drop"]) {
		$error = lang(234); //! no partitioning
	}
}

$not_found = false;
if (!$_POST && $name != "") {
	$foreign_keys = foreign_keys($TABLE);
	$row = idx($foreign_keys, $name, array());
	$not_found = !$row;
}
$name_pattern = str_replace("{table}", $TABLE, adminer()->namePattern("FOREIGN"));
$name_re = "^" . str_replace('\{columns\}', '.*', preg_quote($name_pattern)) . "$";

page_header(
	($name != "" ? lang(235) : lang(166)),
	$error,
	array("table" => $TABLE),
	h($name != "" ? $name : $TABLE),
	$not_found,
	doc_link(array(
		'sql' => "innodb-foreign-key-constraints.html",
		'mariadb' => "foreign-keys/",
		'pgsql' => "sql-createtable.html#SQL-CREATETABLE-PARMS-REFERENCES",
		'cockroach' => "foreign-key",
		'mssql' => "t-sql/statements/create-table-transact-sql",
		'oracle' => "sqlrf/constraint.html",
	))
);

if ($_POST) {
	ksort($row["source"]);
	if ($_POST["change"] || $_POST["change-js"]) {
		$row["target"] = array();
	} else {
		$row["source"][] = "";
	}
} elseif ($name != "") {
	$row["source"][] = "";
	$row["constraint"] = $name;
} else {
	$row["table"] = $TABLE;
	$row["source"] = array("");
	$row["constraint"] = str_replace("{columns}", "", $name_pattern);
}
?>

<form method="post">
<?php
$source = array_keys(fields($TABLE)); //! no text and blob
if ($row["db"] != "") {
	connection()->select_db($row["db"]);
}
$orig_schema = null;
if ($row["ns"] != "") {
	$orig_schema = get_schema();
	set_schema($row["ns"]);
}
$referencable = array_keys(array_filter(table_status('', true), function (array $table_status): bool {
	return !$table_status["dependent"] && fk_support($table_status);
}));
$target = array_keys(fields(in_array($row["table"], $referencable) ? $row["table"] : reset($referencable)));
$attrs = on('change', 'foreignChange');
echo "<p><label>" . lang(236) . ": " . html_select("table", $referencable, $row["table"], $attrs) . "</label>\n";
if (support("scheme")) {
	$ns = ($row["ns"] != "" ? $row["ns"] : $_GET["ns"]);
	$schemas = array_filter(adminer()->schemas(), function ($schema) use ($ns) {
		return !driver()->isSystem(DB, $schema) || $schema == $ns || $schema == $_GET["ns"];
	});
	echo "<label>" . lang(16) . ": " . html_select("ns", $schemas, $ns, $attrs) . "</label>";
	if ($orig_schema !== null) {
		set_schema($orig_schema);
	}
} elseif (JUSH != "sqlite") {
	$selected = ($row["db"] != "" ? $row["db"] : DB);
	$dbs = array();
	foreach (adminer()->databases() as $db) {
		if (!driver()->isSystem($db) || $db == $selected || $db == DB) {
			$dbs[] = $db;
		}
	}
	echo "<label>" . lang(98) . ": " . html_select("db", $dbs, $selected, $attrs) . "</label>";
}
if ($row["db"] != "") {
	connection()->select_db(DB);
}
echo input_hidden("change-js");
?>
<noscript><p><input type='submit' name='change' value='<?php echo lang(237); ?>'></noscript>
<table<?php echo on('change', 'foreignName', $name_re, $name_pattern); ?>>
<thead><tr><th id="label-source"><?php echo lang(163); ?><th id="label-target"><?php echo lang(164); ?><tbody>
<?php
$j = 0;
foreach ($row["source"] as $key => $val) {
	echo "<tr>";
	echo "<td>" . html_select("source[" . (+$key) . "]", array(-1 => "") + $source, $val, ($j == count($row["source"]) - 1 ? on('change', 'foreignAddRow') : ""), "label-source");
	echo "<td>" . html_select("target[" . (+$key) . "]", $target, idx($row["target"], $key), "", "label-target");
	$j++;
}
?>
</table>
<p>
<label><?php echo lang(135); ?>: <?php echo html_select("on_delete", array(-1 => "") + explode("|", driver()->onActions), $row["on_delete"]); ?></label>
<label><?php echo lang(134); ?>: <?php echo html_select("on_update", array(-1 => "") + explode("|", driver()->onActions), $row["on_update"]); ?></label>
<?php echo (support("deferrable") ? html_select("deferrable", array('NOT DEFERRABLE', 'DEFERRABLE', 'DEFERRABLE INITIALLY DEFERRED'), $row["deferrable"]) : ''); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<noscript><p><input type='submit' name='add' value='<?php echo lang(238); ?>'></noscript>
<?php if ($name != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $name)); ?>>
<?php } ?>
<?php
if (JUSH != "sqlite") {
	// expand the fieldset only if the name was typed
	print_fieldset("options", lang(139), $row["constraint"] != $name && !preg_match("($name_re)", $row["constraint"]));
	echo "<label>" . lang(219) . ": <input name='constraint' value='" . h($row["constraint"]) . "' autocapitalize='off'></label>\n";
	echo "</div></fieldset>\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["view"])) {
	?>
<?php
$TABLE = $_GET["view"];
$row = $_POST;
$orig_type = "VIEW";
if (JUSH == "pgsql" && $TABLE != "") {
	$status = table_status1($TABLE);
	$orig_type = strtoupper($status["Engine"]);
}

if ($_POST && !$error) {
	$name = trim($row["name"]);
	$as = " AS\n$row[select]";
	$location = ME . "table=" . url_escape($name);
	$message = lang(239);

	$type = ($_POST["materialized"] ? "MATERIALIZED VIEW" : "VIEW");

	if (!$_POST["drop"] && $TABLE == $name && JUSH != "sqlite" && $type == "VIEW" && $orig_type == "VIEW") {
		query_redirect((JUSH == "mssql" ? "ALTER" : "CREATE OR REPLACE") . " VIEW " . table($name) . $as, $location, $message);
	} else {
		$temp_name = "adminer_" . uniqid();
		drop_create(
			"DROP $orig_type " . table($TABLE),
			"CREATE $type " . table($name) . $as,
			"DROP $type " . table($name),
			"CREATE $type " . table($temp_name) . $as,
			"DROP $type " . table($temp_name),
			($_POST["drop"] ? substr(ME, 0, -1) : $location),
			lang(240),
			$message,
			lang(241),
			$TABLE,
			$name
		);
	}
}

$not_found = false;
if (!$_POST && $TABLE != "") {
	$row = view($TABLE);
	$not_found = !$row["select"]; // an existing view always has a definition
	$row["name"] = $TABLE;
	$row["materialized"] = ($orig_type != "VIEW");
	if (!$error) {
		$error = adminer()->error();
	}
}

page_header(
	($TABLE != "" ? lang(59) : lang(93)),
	$error,
	array("table" => $TABLE),
	h($TABLE),
	$not_found,
	doc_link(array(
		'sql' => "create-view.html",
		'pgsql' => "sql-createview.html",
		'cockroach' => "create-view",
		'mssql' => "t-sql/statements/create-view-transact-sql",
		'sqlite' => "lang_createview.html",
		'oracle' => "sqlrf/CREATE-VIEW.html",
	))
);
?>

<form method="post">
<p><?php echo lang(219); ?>: <input name="name" value="<?php echo h($row["name"]); ?>" data-maxlength="64" autocapitalize="off">
<?php echo (support("materializedview") ? " " . checkbox("materialized", 1, $row["materialized"], lang(157)) : ""); ?>
<p><?php textarea("select", $row["select"]); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($TABLE != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $TABLE)); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["event"])) {
	?>
<?php
$EVENT = $_GET["event"];
$intervals = array("YEAR", "QUARTER", "MONTH", "DAY", "HOUR", "MINUTE", "WEEK", "SECOND", "YEAR_MONTH", "DAY_HOUR", "DAY_MINUTE", "DAY_SECOND", "HOUR_MINUTE", "HOUR_SECOND", "MINUTE_SECOND");
$statuses = array("ENABLED" => "ENABLE", "DISABLED" => "DISABLE", "SLAVESIDE_DISABLED" => "DISABLE ON SLAVE");
$row = $_POST;

if ($_POST && !$error) {
	if ($_POST["drop"]) {
		query_redirect("DROP EVENT " . idf_escape($EVENT), substr(ME, 0, -1), lang(242));
	} elseif (in_array($row["INTERVAL_FIELD"], $intervals) && isset($statuses[$row["STATUS"]])) {
		$schedule = "\nON SCHEDULE " . ($row["INTERVAL_VALUE"]
			? "EVERY " . q($row["INTERVAL_VALUE"]) . " $row[INTERVAL_FIELD]"
			. ($row["STARTS"] ? " STARTS " . q($row["STARTS"]) : "")
			. ($row["ENDS"] ? " ENDS " . q($row["ENDS"]) : "") //! ALTER EVENT doesn't drop ENDS - MySQL bug #39173
			: "AT " . q($row["STARTS"])
			) . " ON COMPLETION" . ($row["ON_COMPLETION"] ? "" : " NOT") . " PRESERVE"
		;

		queries_redirect(
			substr(ME, 0, -1),
			($EVENT != "" ? lang(243) : lang(244)),
			queries(
				($EVENT != ""
				? "ALTER EVENT " . idf_escape($EVENT) . $schedule . ($EVENT != $row["EVENT_NAME"] ? "\nRENAME TO " . idf_escape($row["EVENT_NAME"]) : "")
				: "CREATE EVENT " . idf_escape($row["EVENT_NAME"]) . $schedule
				) . "\n" . $statuses[$row["STATUS"]] . " COMMENT " . q($row["EVENT_COMMENT"])
				. rtrim(" DO\n$row[EVENT_DEFINITION]", ";") . ";"
			)
		);
	}
}

$not_found = false;
if (!$row && $EVENT != "") {
	$rows = get_rows("SELECT * FROM information_schema.EVENTS WHERE EVENT_SCHEMA = " . q(DB) . " AND EVENT_NAME = " . q($EVENT));
	$not_found = !$rows;
	$row = reset($rows);
}

page_header(
	($EVENT != "" ? lang(245) . ": " . h($EVENT) : lang(246)),
	$error,
	"#events",
	"",
	$not_found,
	doc_link(array('sql' => "create-event.html"))
);
?>

<form method="post">
<table class="layout">
<tr><th><?php echo lang(219); ?><td><input name="EVENT_NAME" value="<?php echo h($row["EVENT_NAME"]); ?>" data-maxlength="64" autocapitalize="off">
<tr><th title="datetime"><?php echo lang(247); ?><td><input name="STARTS" value="<?php echo h("$row[EXECUTE_AT]$row[STARTS]"); ?>">
<tr><th title="datetime"><?php echo lang(248); ?><td><input name="ENDS" value="<?php echo h($row["ENDS"]); ?>">
<tr><th><?php echo lang(249); ?>
<td><input type="number" name="INTERVAL_VALUE" value="<?php echo h($row["INTERVAL_VALUE"]); ?>" class="size"> <?php echo html_select("INTERVAL_FIELD", $intervals, $row["INTERVAL_FIELD"]); ?>
<tr><th><?php echo lang(97); ?><td><?php echo html_select("STATUS", $statuses, $row["STATUS"]); ?>
<tr><th><?php echo lang(66); ?><td><input name="EVENT_COMMENT" value="<?php echo h($row["EVENT_COMMENT"]); ?>" data-maxlength="64">
<tr><th><td><?php echo checkbox("ON_COMPLETION", "PRESERVE", $row["ON_COMPLETION"] == "PRESERVE", lang(250)); ?>
</table>
<p><?php textarea("EVENT_DEFINITION", $row["EVENT_DEFINITION"]); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($EVENT != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $EVENT)); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["procedure"])) {
	?>
<?php
$PROCEDURE = ($_GET["name"] ?: $_GET["procedure"]);
$routine = (isset($_GET["function"]) ? "FUNCTION" : "PROCEDURE");
$row = $_POST;
$row["fields"] = (array) $row["fields"];

if ($_POST && !process_fields($row["fields"]) && !$error) {
	foreach ($row["fields"] as $key => $field) {
		if ($field["field"] == "") {
			unset($row["fields"][$key]);
		}
	}

	$old_routine = routine($_GET["procedure"], $routine);
	$old_id = ($old_routine ? routine_id($PROCEDURE, $old_routine) : ""); // there's no old routine when creating one
	$new_id = routine_id($row["name"], $row);
	$create = create_routine($routine, $row);
	$location = substr(ME, 0, -1);
	$message = lang(251);
	$fields = $row["fields"];
	ksort($fields); // the same order as in create_routine()
	$fields = array_values($fields);
	$removed_default = false; // PostgreSQL can't remove a parameter default by OR REPLACE
	if (JUSH == "pgsql" && $old_routine) {
		foreach ($old_routine["fields"] as $i => $field) {
			if ($field["default"] != "" && $fields[$i]["default"] == "") {
				$removed_default = true;
				break;
			}
		}
	}

	if (!$_POST["drop"] && $old_id == $new_id && !$removed_default && connection()->flavor != "mysql") {
		queries_redirect($location, $message, queries(substr_replace($create, (JUSH == "mssql" ? ' OR ALTER' : ' OR REPLACE'), 6, 0))); // 6 - strlen('CREATE')
	} else {
		$temp_name = "adminer_" . uniqid();
		drop_create(
			"DROP $routine $old_id",
			$create,
			"DROP $routine $new_id",
			create_routine($routine, array("name" => $temp_name) + $row),
			"DROP $routine " . routine_id($temp_name, $row),
			$location,
			lang(252),
			$message,
			lang(253),
			$PROCEDURE,
			$row["name"]
		);
	}
}

$not_found = false;
if (!$_POST && $PROCEDURE != "") {
	$row = routine($_GET["procedure"], $routine);
	$not_found = !$row;
	$row["name"] = $PROCEDURE;
}

$routine_lower = strtolower($routine);
page_header(
	($PROCEDURE != ""
		? (isset($_GET["function"]) ? lang(170) : lang(254)) . ": " . h($PROCEDURE)
		: (isset($_GET["function"]) ? lang(255) : lang(256))
	),
	$error,
	"#routines",
	"",
	$not_found,
	doc_link(array(
		'sql' => "create-procedure.html", // the same page documents CREATE FUNCTION
		'mariadb' => "create-$routine_lower/",
		'pgsql' => "sql-create$routine_lower.html",
		'cockroach' => "create-$routine_lower",
		'mssql' => "t-sql/statements/create-$routine_lower-transact-sql",
	))
);

if (!$_POST && $PROCEDURE == "") {
	$row["language"] = "sql";
}

$collations = (JUSH == "sql" ? flat_collations() : array()); // other drivers don't support collation in routine parameters
$routine_languages = routine_languages();
echo ($collations ? "<datalist id='collations'>" . optionlist($collations) . "</datalist>" : "");
?>

<form method="post" id="form">
<p><?php echo lang(219); ?>: <input name="name" value="<?php echo h($row["name"]); ?>" data-maxlength="64" autocapitalize="off">
<?php echo ($routine_languages ? "<label>" . lang(30) . ": "
	. html_select("language", array_keys($routine_languages), $row["language"], on('change', 'routineLanguage', $routine_languages))
	. "</label>\n" : ""); ?>
<input type='submit' value='<?php echo lang(24); ?>'>
<div class="scrollable">
<table id="edit-fields" class="nowrap">
<?php
edit_fields($row["fields"], $collations, $routine);
if (isset($_GET["function"])) {
	echo "<tr><td>" . lang(257);
	edit_type("returns", (array) $row["returns"], $collations, array(), (JUSH == "pgsql" ? array("void", "trigger") : array()));
}
?>
</table>
<?php echo script("editFields();"); ?>
</div>
<p><?php textarea("definition", $row["definition"], 20, 80, ($routine_languages[$row["language"]] ?: JUSH)); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($PROCEDURE != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $PROCEDURE)); ?>>
<?php } ?>
<?php
$routine_options = routine_options($routine);
if ($routine_options) {
	$options_visible = false;
	foreach ($routine_options as $key => $values) {
		$default = ($values ? reset($values) : "");
		$row["options"][$key] = idx($row["options"], $key, $default);
		if ($row["options"][$key] != $default) {
			$options_visible = true; // expand the fieldset only if the routine has a non-default characteristic
		}
	}
	print_fieldset("options", lang(139), $options_visible);
	echo "<table class='layout'>\n";
	foreach ($routine_options as $key => $values) {
		$label = "label-option-$key";
		$title = str_replace("_", " ", $key);
		$select = array();
		foreach ($values as $value) {
			$select[$value] = (strpos($value, "$title ") === 0 ? substr($value, strlen($title) + 1) : $value); // don't repeat the header in the options, e.g. SQL SECURITY: DEFINER
		}
		echo "<tr><th id='$label'>$title<td>" . ($select
			? html_select("options[$key]", $select, $row["options"][$key], "", $label)
			: "<input name='options[$key]' value='" . h($row["options"][$key]) . "' aria-labelledby='$label' autocapitalize='off'>"
		) . "\n";
	}
	echo "</table>\n</div></fieldset>\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["sequence"])) {
	?>
<?php
$SEQUENCE = $_GET["sequence"];
$row = $_POST;

if ($_POST && !$error) {
	$link = substr(ME, 0, -1);
	$name = trim($row["name"]);
	if ($_POST["drop"]) {
		query_redirect("DROP SEQUENCE " . idf_escape($SEQUENCE), $link, lang(258));
	} elseif ($SEQUENCE == "") {
		query_redirect("CREATE SEQUENCE " . idf_escape($name), $link, lang(259));
	} elseif ($SEQUENCE != $name) {
		query_redirect("ALTER SEQUENCE " . idf_escape($SEQUENCE) . " RENAME TO " . idf_escape($name), $link, lang(260));
	} else {
		redirect($link);
	}
}

// not information_schema.sequences which omits the sequences of identity columns, the same as in db.inc.php
$not_found = (!$_POST && $SEQUENCE != ""
	&& !get_val("SELECT relname FROM pg_class WHERE relkind = 'S' AND relnamespace = " . driver()->nsOid . " AND relname = " . q($SEQUENCE))
);

page_header(
	($SEQUENCE != "" ? lang(261) . ": " . h($SEQUENCE) : lang(262)),
	$error,
	"#sequences",
	"",
	$not_found,
	doc_link(array(
		'pgsql' => "sql-createsequence.html",
		'cockroach' => "create-sequence",
	))
);

if (!$row) {
	$row["name"] = $SEQUENCE;
}
?>

<form method="post">
<p><input name="name" value="<?php echo h($row["name"]); ?>" autocapitalize="off">
<input type='submit' value='<?php echo lang(24); ?>'>
<?php
if ($SEQUENCE != "") {
	echo "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm(lang(209, $SEQUENCE)) . ">\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["type"])) {
	?>
<?php
/** Get values of AS ENUM (...)
* @return ?list<string> SQL literals, null if the definition is not an enum
*/
function enum_values(string $definition): ?array {
	$value = "'(?:[^']|'')*'"; // a value can't contain an unescaped apostrophe so it's safe to use it in a query
	if (!preg_match('~^AS\s+ENUM\s*\(\s*(' . $value . '(?:\s*,\s*' . $value . ')*)\s*\)$~i', $definition, $match)) {
		return null;
	}
	preg_match_all('~' . $value . '~', $match[1], $matches);
	return $matches[0];
}

/** Get queries adding values to an enum type
* @return ?list<string> null if the definitions differ by anything else than added values
*/
function add_enum_values(string $type, string $old, string $new): ?array {
	$old_values = enum_values($old);
	$new_values = enum_values($new);
	if ($old_values === null || $new_values === null) {
		return null;
	}
	$return = array();
	$i = 0; // number of original values matched so far
	foreach ($new_values as $value) {
		if ($value === idx($old_values, $i)) {
			$i++;
		} else {
			// ALTER TYPE ADD VALUE can't run inside a transaction before PostgreSQL 12, queries() doesn't start one
			$return[] = "ALTER TYPE " . idf_escape($type) . " ADD VALUE $value"
				. ($i < count($old_values) ? " BEFORE " . $old_values[$i] : "");
		}
	}
	return ($i == count($old_values) ? $return : null); // a value was renamed, removed or reordered
}

$TYPE = $_GET["type"];
$row = $_POST;
// types(true) is the list used for the links to this page in table structure
$type_id = ($TYPE != "" ? array_search($TYPE, types(true)) : 0);
$type = ($type_id ? type_definition(+$type_id) : array()); // 0 - the type is being created, false - it doesn't exist
$object = ($type["kind"] == 'd' ? "DOMAIN" : "TYPE"); // domains are created, altered and dropped as DOMAIN

if ($_POST && !$error) {
	$link = substr(ME, 0, -1);
	$name = trim($row["name"]);
	$as = trim(str_replace("\r", "", $row["as"])); // the browser sends CRLF in <textarea>, type_definition() returns LF
	// CREATE TYPE accepts AS ENUM (...), AS RANGE (...), AS (...) and (INPUT = ...), anything else after AS is a base type of a domain
	$new_object = (preg_match('~^AS\s+(?!ENUM\b|RANGE\b|\()~i', $as) ? "DOMAIN" : "TYPE");
	$message = lang(263);
	// renaming and adding enum values are the only changes not requiring to re-create the type
	$alter = (!$_POST["drop"] && $TYPE != "" && $new_object == $object
		? ($as == $type["definition"] ? array() : add_enum_values($TYPE, $type["definition"], $as))
		: null
	);
	if ($alter !== null) {
		if ($TYPE != $name) {
			$alter[] = "ALTER $object " . idf_escape($TYPE) . " RENAME TO " . idf_escape($name); // after ADD VALUE which uses the original name
		}
		if (!$alter) {
			redirect($link);
		}
		$failed = false;
		foreach ($alter as $query) {
			if (!queries($query)) {
				$failed = true;
				break;
			}
		}
		queries_redirect($link, $message, !$failed);
	} else {
		// there's no CREATE OR REPLACE TYPE so the type is dropped and created again
		$temp_name = "adminer_" . uniqid();
		drop_create(
			"DROP $object " . idf_escape($TYPE),
			"CREATE $new_object " . idf_escape($name) . " $as",
			"DROP $new_object " . idf_escape($name),
			"CREATE $new_object " . idf_escape($temp_name) . " $as",
			"DROP $new_object " . idf_escape($temp_name),
			$link,
			lang(264),
			$message,
			lang(265),
			$TYPE,
			$name
		);
	}
}

page_header(
	($TYPE != "" ? lang(266) . ": " . h($TYPE) : lang(267)),
	$error,
	"#user-types",
	"",
	($type_id === false),
	doc_link(array(
		'pgsql' => "sql-createtype.html",
		'cockroach' => "create-type",
	))
);

if (!$row) {
	$row["name"] = $TYPE;
	$row["as"] = ($TYPE != "" ? $type["definition"] : "AS ");
}
?>

<form method="post">
<p>
<?php
echo lang(219) . ": <input name='name' value='" . h($row['name']) . "' autocapitalize='off'>\n";
textarea("as", $row["as"]);
echo "<p><input type='submit' value='" . lang(24) . "'>\n";
if ($TYPE != "") {
	echo "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm(lang(209, $TYPE)) . ">\n";
}
echo input_token();
?>
</form>
<?php
} elseif (isset($_GET["check"])) {
	?>
<?php
$TABLE = $_GET["check"];
$name = "$_GET[name]"; // drop_create() and idf_escape() don't accept null
$row = $_POST;

if ($row && !$error) {
	$location = ME . "table=" . url_escape($TABLE);
	$message_drop = lang(268);
	$message_alter = lang(269);
	$message_create = lang(270);
	// SQLite supports ADD and DROP CONSTRAINT since 3.53, DROP needs a name
	if (JUSH == "sqlite" && !(min_version(3.53) && ($name == "" || idx(driver()->checkConstraints($TABLE), $name) != $name))) {
		$add = ($row["drop"] ? "" : ($row["name"] != "" ? "CONSTRAINT " . idf_escape($row["name"]) . " " : "") . "CHECK ($row[clause])");
		queries_redirect(
			$location,
			($row["drop"] ? $message_drop : ($name != "" ? $message_alter : $message_create)),
			recreate_table($TABLE, $TABLE, array(), array(), array(), "", array(), "$name", $add)
		);
	} else {
		// there's no ALTER CHECK so the constraint is dropped and created again, the old one must survive an invalid new one
		$alter = "ALTER TABLE " . table($TABLE);
		$check = " CHECK ($row[clause])"; //! SQL injection
		$temp_name = "adminer_" . uniqid();
		drop_create(
			"$alter DROP CONSTRAINT " . idf_escape($name),
			"$alter ADD" . ($row["name"] != "" ? " CONSTRAINT " . idf_escape($row["name"]) : "") . $check,
			"$alter DROP CONSTRAINT " . idf_escape($row["name"]),
			"$alter ADD CONSTRAINT " . idf_escape($temp_name) . $check,
			"$alter DROP CONSTRAINT " . idf_escape($temp_name),
			$location,
			$message_drop,
			$message_alter,
			$message_create,
			$name,
			$row["name"]
		);
	}
}

$not_found = false;
if (!$row) {
	$checks = driver()->checkConstraints($TABLE);
	$not_found = ($name != "" && !$checks[$name]);
	// SQLite identifies unnamed checks by their clause
	$row = array("name" => ($name == "" ? object_name("CHECK", $TABLE, array()) : ($checks[$name] != $name ? $name : "")), "clause" => $checks[$name]);
}

page_header(
	($name != "" ? lang(271) : lang(168)),
	$error,
	array("table" => $TABLE),
	h($name != "" ? $name : $TABLE),
	$not_found,
	doc_link(array(
		'sql' => "create-table-check-constraints.html",
		'mariadb' => "constraint/",
		'pgsql' => "ddl-constraints.html#DDL-CONSTRAINTS-CHECK-CONSTRAINTS",
		'cockroach' => "check",
		'mssql' => "relational-databases/tables/create-check-constraints",
		'sqlite' => "lang_createtable.html#check_constraints",
	))
);
?>

<form method="post">
<p><label><?php echo lang(219); ?>: <input name="name" value="<?php echo h($row["name"]); ?>" data-maxlength="64" autocapitalize="off"></label>
<p><?php textarea("clause", $row["clause"]); ?>
<p><input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($name != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $name)); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["trigger"])) {
	?>
<?php
$TABLE = $_GET["trigger"];
$name = "$_GET[name]";
$trigger_options = trigger_options();
$row = trigger($name, $TABLE);
$not_found = ($name != "" && !$row);
$name_pattern = str_replace("{table}", $TABLE, adminer()->namePattern("TRIGGER"));
$row += array("Trigger" => strtr($name_pattern, array("{timing}" => "b", "{event}" => "i", "{columns}" => "", "{type}" => "row")));

if ($_POST) {
	if (!$error && in_array($_POST["Timing"], $trigger_options["Timing"]) && in_array($_POST["Event"], $trigger_options["Event"]) && in_array($_POST["Type"], $trigger_options["Type"])) {
		// don't use drop_create() because there may not be more triggers for the same action
		$on = " ON " . table($TABLE);
		$drop = "DROP TRIGGER " . idf_escape($name) . (JUSH == "pgsql" ? $on : "");
		$location = ME . "table=" . url_escape($TABLE);
		if ($_POST["drop"]) {
			query_redirect($drop, $location, lang(272));
		} else {
			if ($name != "") {
				queries($drop);
			}
			queries_redirect(
				$location,
				($name != "" ? lang(273) : lang(274)),
				queries(create_trigger($on, $_POST))
			);
			if ($name != "") {
				queries(create_trigger($on, $row + array("Type" => reset($trigger_options["Type"]))));
			}
		}
	}
	$row = $_POST;
}

page_header(
	($name != "" ? lang(275) : lang(171)),
	$error,
	array("table" => $TABLE),
	h($name != "" ? $name : $TABLE),
	$not_found,
	doc_link(array(
		'sql' => "create-trigger.html",
		'pgsql' => "sql-createtrigger.html",
		'cockroach' => "create-trigger",
		'mssql' => "t-sql/statements/create-trigger-transact-sql",
		'sqlite' => "lang_createtrigger.html",
		'oracle' => "lnpls/CREATE-TRIGGER-statement.html",
	))
);

$name_re = strtr(preg_quote($name_pattern), array('\{timing\}' => '[abi]', '\{event\}' => '[iud]*', '\{columns\}' => '.*', '\{type\}' => '(row|statement)'));
$trigger_change = on('change', 'triggerChange', "^$name_re$", $name_pattern);
$of_input = on('input', 'triggerChange', "^$name_re$", $name_pattern);
?>

<form method="post" id="form">
<table class="layout">
<tr><th><?php echo lang(276); ?>
<td><?php echo html_select("Timing", $trigger_options["Timing"], $row["Timing"], $trigger_change); ?>
<tr><th><?php echo lang(277); ?><td><?php echo html_select("Event", $trigger_options["Event"], $row["Event"], $trigger_change); ?>
<?php echo (in_array("UPDATE OF", $trigger_options["Event"]) ? " <input name='Of' value='" . h($row["Of"]) . "' class='hidden'$of_input>": ""); ?>
<tr><th><?php echo lang(65); ?><td><?php echo html_select("Type", $trigger_options["Type"], $row["Type"], $trigger_change); ?>
<tr><th><?php echo lang(219); ?><td><input name="Trigger" value="<?php echo h($row["Trigger"]); ?>" data-maxlength="64" autocapitalize="off">
</table>
<?php echo script("fire(qs('#form')['Timing'], 'change');"); ?>
<p><?php textarea("Statement", $row["Statement"]); ?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if ($name != "") { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, $name)); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["user"])) {
	?>
<?php
/** Issue grant or revoke commands
* @param 'GRANT'|'REVOKE' $grant
* @param list<string> $privileges
* @return Result|bool
*/
function grant(string $grant, array $privileges, ?string $columns, string $on) {
	if (!$privileges) {
		return true;
	}
	if ($privileges == array("ALL PRIVILEGES", "GRANT OPTION")) {
		// can't be granted or revoked together
		return ($grant == "GRANT"
			? queries("$grant ALL PRIVILEGES$on WITH GRANT OPTION")
			: queries("$grant ALL PRIVILEGES$on") && queries("$grant GRANT OPTION$on")
		);
	}
	return queries("$grant " . preg_replace('~(GRANT OPTION)\([^)]*\)~', '\1', implode("$columns, ", $privileges) . $columns) . $on);
}

/** Execute a query with a password and remember it with the password replaced by a syntax error
* @param string $format sprintf() format with %s for $user and then for $pass
* @return Result|bool
*/
function queries_password(string $format, string $user, string $pass) {
	// the session must not store the password (even hashed, it is enough for MySQL authentication), the history must not replay the query with a different one
	remember_query(sprintf($format, $user, "<password>"));
	return connection()->query(sprintf($format, $user, q($pass)));
}

$USER = $_GET["user"];
$privileges = array("" => array("All privileges" => ""));
foreach (get_rows("SHOW PRIVILEGES") as $row) {
	foreach (explode(",", ($row["Privilege"] == "Grant option" ? "" : $row["Context"])) as $context) {
		$privileges[$context == "File access on server" ? "Server Admin" : $context][$row["Privilege"]] = $row["Comment"];
	}
}
unset($privileges["Server Admin"]["Usage"]);
foreach ($privileges["Tables"] as $key => $val) {
	unset($privileges["Databases"][$key]);
}

$new_grants = array();
if ($_POST) {
	foreach ($_POST["objects"] as $key => $val) {
		$new_grants[$val] = (array) $new_grants[$val] + idx($_POST["grants"], $key, array());
	}
}
$grants = array();

//! use information_schema for MySQL 5 - column names in column privileges are not escaped
$result = (isset($_GET["host"]) ? connection()->query("SHOW GRANTS FOR " . q($USER) . "@" . q($_GET["host"])) : null);
$not_found = (isset($_GET["host"]) && !$result); // the user doesn't exist
if ($result) {
	while ($row = $result->fetch_row()) {
		if (preg_match('~GRANT (.*) ON (.*) TO ~', $row[0], $match) && preg_match_all('~ *([^(,]*[^ ,(])( *\([^)]+\))?~', $match[1], $matches, PREG_SET_ORDER)) { //! escape the part between ON and TO
			foreach ($matches as $val) {
				if ($val[1] != "USAGE") {
					$grants["$match[2]$val[2]"][$val[1]] = true;
				}
				if (preg_match('~ WITH GRANT OPTION~', $row[0])) { //! don't check inside strings and identifiers
					$grants["$match[2]$val[2]"]["GRANT OPTION"] = true;
				}
			}
		}
	}
}

if ($_POST && !$error) {
	$old_user = (isset($_GET["host"]) ? q($USER) . "@" . q($_GET["host"]) : "''");
	if ($_POST["drop"]) {
		query_redirect("DROP USER $old_user", ME . "privileges=", lang(278));
	} else {
		$new_user = q($_POST["user"]) . "@" . q($_POST["host"]); // if $_GET["host"] is not set then $new_user is always different
		$pass = $_POST["pass"];

		$created = false;
		$result = true;
		if ($old_user != $new_user) {
			$created = queries_password("CREATE USER %s IDENTIFIED BY " . ($_POST["hashed"] ? "PASSWORD %s" : "%s"), $new_user, $pass);
			$result = $created;
		} elseif ($pass != "") {
			$result = queries_password("SET PASSWORD FOR %s = " . (min_version(8, 99) || $_POST["hashed"] ? "%s" : "PASSWORD(%s)"), $new_user, $pass);
		}

		if ($result) {
			$revoke = array();
			foreach ($new_grants as $object => $grant) {
				if (isset($_GET["grant"])) {
					$grant = array_filter($grant);
				}
				$grant = array_keys($grant);
				if (isset($_GET["grant"])) {
					// no rights to mysql.user table
					$revoke = array_diff(array_keys(array_filter($new_grants[$object], 'strlen')), $grant);
				} elseif ($old_user == $new_user) {
					$old_grant = array_keys((array) $grants[$object]);
					$revoke = array_diff($old_grant, $grant);
					$grant = array_diff($grant, $old_grant);
					unset($grants[$object]);
				}
				if (
					preg_match('~^(.+)\s*(\(.*\))?$~U', $object, $match) && (
					!grant("REVOKE", $revoke, $match[2], " ON $match[1] FROM $new_user") //! SQL injection
					|| !grant("GRANT", $grant, $match[2], " ON $match[1] TO $new_user"))
				) {
					$result = false;
					break;
				}
			}
		}

		if ($result && isset($_GET["host"])) {
			if ($old_user != $new_user) {
				queries("DROP USER $old_user");
			} elseif (!isset($_GET["grant"])) {
				foreach ($grants as $object => $revoke) {
					if (preg_match('~^(.+)(\(.*\))?$~U', $object, $match)) {
						grant("REVOKE", array_keys($revoke), $match[2], " ON $match[1] FROM $new_user");
					}
				}
			}
		}

		if ($result && !Queries::$queries) {
			redirect(ME . "privileges="); // nothing was changed
		}
		queries_redirect(ME . "privileges=", (isset($_GET["host"]) ? lang(279) : lang(280)), $result);

		if ($created) {
			// delete new user in case of an error
			connection()->query("DROP USER $new_user");
		}
	}
}

page_header(
	(isset($_GET["host"]) ? lang(50) . ": " . h("$USER@$_GET[host]") : lang(179)),
	$error,
	array("privileges" => array('', lang(86))),
	"",
	$not_found,
	doc_link(array('sql' => "grant.html", 'mariadb' => "grant")) // grant/ redirects to a search
);

$row = $_POST;
if ($row) {
	$grants = $new_grants;
} else {
	$row = $_GET + array("host" => get_val("SELECT SUBSTRING_INDEX(CURRENT_USER, '@', -1)")); // create user on the same domain by default
	$grants[(DB == "" || $grants ? "" : idf_escape(addcslashes(DB, "%_\\"))) . ".*"] = array();
}

?>
<form method="post">
<table class="layout">
<tr><th><?php echo lang(48); ?><td><input name="host" data-maxlength="60" value="<?php echo h($row["host"]); ?>" autocapitalize="off">
<tr><th><?php echo lang(50); ?><td><input name="user" data-maxlength="80" value="<?php echo h($row["user"]); ?>" autocapitalize="off">
<tr><th><?php echo lang(51); ?><td><input name="pass" id="pass" value="<?php echo h($row["pass"]); ?>" autocomplete="new-password">
<?php echo ($row["hashed"] ? "" : script("typePassword(qs('#pass'));")); ?>
<?php echo (min_version(8, 99) ? "" : checkbox("hashed", 1, $row["hashed"], lang(281), on('click', 'hashedClick'))); ?>
</table>

<?php
//! MAX_* limits, REQUIRE
echo "<table class='odds'>\n";
echo "<thead><tr><th colspan='2'>" . lang(86);
$i = 0;
foreach ($grants as $object => $grant) {
	echo '<th>' . ($object != "*.*"
		? "<input name='objects[$i]' value='" . h($object) . "' size='10' autocapitalize='off'>"
		: input_hidden("objects[$i]", "*.*") . "*.*"
	); //! separate db, table, columns, PROCEDURE|FUNCTION, routine
	$i++;
}
echo "<tbody>\n";

foreach (
	array(
		"" => "",
		"Server Admin" => lang(48),
		"Databases" => lang(17),
		"Tables" => lang(159),
		"Procedures" => lang(282),
	) as $context => $desc
) {
	foreach ((array) $privileges[$context] as $privilege => $comment) {
		echo "<tr><td" . ($desc ? ">$desc<td" : " colspan='2'") . ' lang="en" title="' . h($comment) . '">' . h($privilege);
		$i = 0;
		foreach ($grants as $object => $grant) {
			$name = "'grants[$i][" . h(strtoupper($privilege)) . "]'";
			$value = $grant[strtoupper($privilege)];
			if ($context == "Server Admin" && $object != (isset($grants["*.*"]) ? "*.*" : ".*")) {
				echo "<td>";
			} elseif (isset($_GET["grant"])) {
				echo "<td><select name=$name><option><option value='1'" . ($value ? " selected" : "") . ">" . lang(283)
					. "<option value='0'" . ($value == "0" ? " selected" : "") . ">" . lang(284) . "</select>";
			} else {
				echo "<td align='center'><label class='block'>";
				echo "<input type='checkbox' name=$name value='1'" . ($value ? " checked" : "") . ($privilege == "All privileges"
					? " id='grants-$i-all'" //! uncheck all except grant if all is checked
					: ($privilege == "Grant option" ? "" : on('click', 'grantsClick', "grants-$i-all"))
				) . ">";
				echo "</label>";
			}
			$i++;
		}
	}
}

echo "</table>\n";
?>
<p>
<input type='submit' value='<?php echo lang(24); ?>'>
<?php if (isset($_GET["host"])) { ?>
<input type='submit' name='drop' value='<?php echo lang(155); ?>'<?php echo confirm(lang(209, "$USER@$_GET[host]")); ?>>
<?php } ?>
<?php echo input_token(); ?>
</form>
<?php
} elseif (isset($_GET["processlist"])) {
	?>
<?php
if (support("kill")) {
	if ($_POST && !$error) {
		$killed = 0;
		foreach ((array) $_POST["kill"] as $val) {
			if (adminer()->killProcess($val)) {
				$killed++;
			}
		}
		queries_redirect(ME . "processlist=", lang(285, $killed), $killed || !$_POST["kill"]);
	}
}

page_header(lang(95), $error);
?>

<form method="post">
<div class="scrollable">
<table class="nowrap checkable odds"<?php echo on('click', 'tableClick') . on('dblclick', 'tableClick'); ?>>
<?php
// HTML valid because there is always at least one process
$i = -1;
foreach (adminer()->processList() as $i => $row) {
	if (!$i) {
		echo "<thead><tr lang='en'>" . (support("kill") ? "<td class='hover'>" : "");
		foreach ($row as $key => $val) {
			echo "<th>$key" . doc_link(array(
				'sql' => "show-processlist.html#processlist_" . strtolower($key),
				'pgsql' => "monitoring-stats.html#PG-STAT-ACTIVITY-VIEW",
				'oracle' => "refrn/V-SESSION.html",
			));
		}
		echo "<tbody>\n";
	}
	$id_key = (JUSH == "sql" ? "Id" : "pid");
	echo "<tr>" . (support("kill") ? "<td class='hover'>" . checkbox("kill[]", $row[$id_key], 0, "", "", "", "process-$i") : "");
	foreach ($row as $key => $val) {
		echo "<td" . ($key == $id_key ? " id='process-$i'" : "") . ">" . ($val != "" && (
			(JUSH == "sql" && $key == "Info" && preg_match("~Query|Killed~", $row["Command"])) ||
			(JUSH == "pgsql" && $key == "query") ||
			(JUSH == "oracle" && $key == "sql_text"))
			? "<code class='sql jush-" . JUSH . "' data-full='" . h($val) . "'>" . shorten_utf8($val, 100, "</code>")
				. ' <a href="' . h(($row["db"] != "" ? preg_replace('~&db=[^&]*~', '', ME) . "db=" . url_escape($row["db"]) . "&" : ME) . "sql=" . url_escape($val)) . '">' . lang(286) . '</a>'
				. ' ' . copy_icon()
			: h($val)
		);
	}
	echo "\n";
}
?>
</table>
</div>
<p>
<?php
echo script("copyCode(qsl('table'));");
if (support("kill")) {
	echo format_number($i + 1) . "/" . lang(287, max_connections());
	echo "<p><input type='submit' value='" . lang(288) . "'>\n";
}
echo input_token();
?>
</form>
<?php echo script("tableCheck();"); ?>
<?php
} elseif ($_GET["select"] != "") { // an empty select= is the database overview in a driver with a single table
	?>
<?php
$TABLE = $_GET["select"];
$table_status = table_status1($TABLE);
$indexes = indexes($TABLE);
$fields = fields($TABLE);
$foreign_keys = column_foreign_keys($TABLE);
$oid = $table_status["Oid"];

$rights = array(); // privilege => 0
$columns = array(); // selectable columns
$search_columns = array(); // searchable columns
$order_columns = array(); // sortable columns
$text_length = null; // null - no column can be shortened
foreach ($fields as $key => $field) {
	$name = adminer()->fieldName($field);
	$name_plain = html_entity_decode(strip_tags($name), ENT_QUOTES);
	if (isset($field["privileges"]["select"]) && $name != "") {
		$columns[$key] = $name_plain;
		if (is_shortable($field)) {
			$text_length = adminer()->selectLengthProcess();
		}
	}
	if (isset($field["privileges"]["where"]) && $name != "") {
		$search_columns[$key] = $name_plain;
	}
	if (isset($field["privileges"]["order"]) && $name != "") {
		$order_columns[$key] = $name_plain;
	}
	$rights += $field["privileges"];
}

list($select, $group) = adminer()->selectColumnsProcess($columns, $indexes);
$select = array_unique($select);
$group = array_unique($group);
$is_group = count($group) < count($select);
$where = adminer()->selectSearchProcess($fields, $indexes, $table_status);
$order = adminer()->selectOrderProcess($fields, $indexes);
if ($is_group) {
	// sorting by a column neither grouped nor aggregated is an error or sorts by a random row of the group
	$order = array_values(array_filter($order, function ($val) use ($select) {
		return in_array(preg_replace('~ DESC( NULLS LAST)?$~', '', $val), $select);
	}));
}
$limit = adminer()->selectLimitProcess();

if ($_GET["val"] && is_ajax()) {
	header("Content-Type: text/plain; charset=utf-8");
	foreach ($_GET["val"] as $unique_idf => $row) {
		$col = bracket_escape(key($row), true); // true - back
		$as = convert_field($fields[$col]);
		$select = array($as ?: idf_escape($col));
		$where[] = where_check(bracket_escape($unique_idf, true), $fields); // true - back
		$return = driver()->select($TABLE, $select, $where, $select);
		if ($return) {
			echo first($return->fetch_row());
		}
	}
	exit;
}

$primary = $unselected = array();
foreach ($indexes as $index) {
	if ($index["type"] == "PRIMARY") {
		$primary = array_flip($index["columns"]);
		$unselected = ($select ? $primary : array());
		foreach ($unselected as $key => $val) {
			if (in_array(idf_escape($key), $select)) {
				unset($unselected[$key]);
			}
		}
		break;
	}
}
if ($oid && !$primary) {
	$primary = $unselected = array($oid => 0);
	$indexes[] = array("type" => "PRIMARY", "columns" => array($oid));
}

if ($_POST && !$error) {
	$where_check = $where;
	if (!$_POST["all"] && is_array($_POST["check"])) {
		$checks = array();
		foreach ($_POST["check"] as $check) {
			$checks[] = where_check($check, $fields);
		}
		$where_check[] = "((" . implode(") OR (", $checks) . "))";
	}
	$where_export = $where_check; // the drivers unable to parse the query get the conditions in this array
	$where_check = ($where_check ? "\nWHERE " . implode(" AND ", $where_check) : "");
	if ($_POST["export"]) {
		save_settings(array("output" => $_POST["output"], "format" => $_POST["format"]), "adminer_import");
		dump_headers($TABLE);
		adminer()->dumpTable($TABLE, "");
		$select_export = ($select ?: array("*"));
		$convert_fields = convert_fields($columns, $fields, $select);
		if ($convert_fields) {
			$select_export[] = substr($convert_fields, 2); // 2 - strlen(", ")
		}
		$query = ""; // empty query - the driver selects the rows from the parts
		if (is_array($_POST["check"]) && !$primary) {
			$from = implode(", ", $select_export) . "\nFROM " . table($TABLE);
			$group_by = ($group && $is_group ? "\nGROUP BY " . implode(", ", $group) : "") . ($order ? "\nORDER BY " . implode(", ", $order) : "");
			$union = array();
			foreach ($_POST["check"] as $val) {
				// where is not unique so OR can't be used
				$union[] = "(SELECT" . limit($from, "\nWHERE " . ($where ? implode(" AND ", $where) . " AND " : "") . where_check($val, $fields) . $group_by, 1) . ")";
			}
			$query = implode(" UNION ALL ", $union);
		}
		adminer()->dumpData($TABLE, "table", $query, $select_export, $where_export, ($is_group ? $group : array()), $order);
		adminer()->dumpFooter();
		exit;
	}

	if (!adminer()->selectEmailProcess($where, $foreign_keys)) {
		if ($_POST["save"] || $_POST["delete"]) { // edit
			$result = true;
			$affected = 0;
			$begin = false;
			$set = array();
			if (!$_POST["delete"]) {
				foreach ($fields as $name => $val) {
					$idf = bracket_escape($name);
					if (isset($_POST["fields"][$idf]) || $_FILES["fields-$idf"]) {
						$val = process_input($fields[$name]);
						if ($val !== null && ($_POST["clone"] || $val !== false)) {
							$set[idf_escape($name)] = ($val !== false ? $val : idf_escape($name));
						}
					}
				}
			}
			if ($_POST["delete"] || $set) {
				$query = ($_POST["clone"] ? "INTO " . table($TABLE) . " (" . implode(", ", array_keys($set)) . ")\nSELECT " . implode(", ", $set) . "\nFROM " . table($TABLE) : "");
				if ($_POST["all"] || ($primary && is_array($_POST["check"])) || $is_group) {
					$result = ($_POST["delete"]
						? driver()->delete($TABLE, $where_check)
						: ($_POST["clone"]
							? queries("INSERT $query$where_check" . driver()->insertReturning($TABLE))
							: driver()->update($TABLE, $set, $where_check)
						)
					);
					$affected = connection()->affected_rows;
					if (is_object($result)) { // PostgreSQL with RETURNING fills num_rows
						$affected += $result->num_rows;
					}
				} else {
					$begin = count((array) $_POST["check"]) > 1 && driver()->begin();
					foreach ((array) $_POST["check"] as $val) {
						// where is not unique so OR can't be used
						$where2 = "\nWHERE " . ($where ? implode(" AND ", $where) . " AND " : "") . where_check($val, $fields);
						$result = ($_POST["delete"]
							? driver()->delete($TABLE, $where2, 1)
							: ($_POST["clone"]
								? queries("INSERT" . limit1($TABLE, $query, $where2))
								: driver()->update($TABLE, $set, $where2, 1)
							)
						);
						if (!$result) {
							break;
						}
						$affected += connection()->affected_rows;
					}
					if ($begin && $result && !driver()->commit()) { // $result is not overwritten to keep the Result object for last_id()
						$result = false;
					}
				}
			}
			$message = lang(181, $affected);
			if ($_POST["clone"] && $result && $affected == 1) {
				$last_id = last_id($result);
				if ($last_id) {
					$message = lang(202, " $last_id");
				}
			}
			queries_redirect(remove_from_uri($_POST["all"] && $_POST["delete"] ? "page|next" : ""), $message, $result);
			if ($begin) {
				driver()->rollback(); // after queries_redirect() to not overwrite error
			}
			if (!$_POST["delete"]) {
				$post_fields = (array) $_POST["fields"];
				edit_form($TABLE, array_intersect_key($fields, $post_fields), $post_fields, !$_POST["clone"], $error);
				page_footer();
				exit;
			}

		} elseif (!$_POST["import"]) { // modify
			$result = true;
			$affected = 0;
			$begin = count((array) $_POST["val"]) > 1 && driver()->begin();
			foreach ((array) $_POST["val"] as $unique_idf => $row) {
				$set = array();
				foreach ($row as $key => $val) {
					$key = bracket_escape($key, true); // true - back
					$set[idf_escape($key)] = (preg_match('~char|text|string~', $fields[$key]["type"]) || $val != "" ? adminer()->processInput($fields[$key], $val) : "NULL");
				}
				$result = driver()->update(
					$TABLE,
					$set,
					// true - back
					" WHERE " . ($where ? implode(" AND ", $where) . " AND " : "") . where_check(bracket_escape($unique_idf, true), $fields),
					($is_group || $primary ? 0 : 1),
					" "
				);
				if (!$result) {
					break;
				}
				$affected += connection()->affected_rows;
			}
			if ($begin) {
				$result = $result && driver()->commit();
			}
			queries_redirect(remove_from_uri(), lang(181, $affected), $result);
			if ($begin) {
				driver()->rollback(); // after queries_redirect() to not overwrite error
			}

		} else { // import
			save_settings(array("format" => $_POST["separator"]), "adminer_import");
			$file = get_file("csv_file", true);
			if (!is_string($file)) {
				$error = upload_error($file);
			} elseif (!preg_match('~~u', $file)) {
				$error = lang(289);
			} else {
				$cols = array_keys($fields);
				$separator = ($_POST["separator"] == "csv" ? "," : ($_POST["separator"] == "tsv" ? "\t" : ";"));
				$csv = parse_csv($file, $separator);
				$affected = count($csv);
				driver()->begin();
				$rows = array();
				foreach ($csv as $key => $values) {
					if (!$key && (driver()->primary != "" || !array_diff($values, $cols))) { //! doesn't work with column names containing ",\n
						// first row corresponds to column names - use it for table structure; the drivers without a schema don't know all columns and their order
						$cols = $values;
						$affected--;
					} else {
						$set = array();
						foreach ($values as $i => $col) {
							$field = idx($fields, $cols[$i], array("null" => true)); // unknown in the drivers without a schema
							$set[idf_escape($cols[$i])] = ($col == "" && $field["null"] ? "NULL" : q(csv_value($col)));
						}
						$rows[] = $set;
					}
				}
				$result = (!$rows || driver()->insertUpdate($TABLE, $rows, $primary));
				if ($result) {
					driver()->commit();
				}
				queries_redirect(remove_from_uri("page|next"), lang(290, $affected), $result);
				driver()->rollback(); // after queries_redirect() to not overwrite error
			}
		}
	}
}

$table_name = adminer()->tableName($table_status);
if (is_ajax()) {
	page_headers();
	ob_start();
} else {
	page_header(
		lang(69) . ": $table_name",
		$error,
		array(),
		"",
		(!$fields && support("table")),
		($fields ? doc_link(array(JUSH => driver()->tableHelp($TABLE, is_view($table_status)))) : "")
	);
}

$set = null;
if (isset($rights["insert"]) || !support("table")) {
	$set = "";
	foreach ((array) $_GET["where"] as $val) {
		$value = $val["val"];
		if (is_array($value)) { // enum checkboxes in Editor send the values prefixed by "val-"
			$value = (count($value) == 1 && preg_match('~^val-(.*)~s', reset($value), $match) ? $match[1] : "");
		}
		if (
			$val["col"] != "" && $value != ""
			&& ($val["op"] == "=" || (!$val["op"] && (is_array($val["val"]) || !preg_match('~[_%]~', $value)))) // an empty operator means LIKE in Editor
		) {
			$set .= "&set[" . url_escape(bracket_escape($val["col"])) . "]=" . url_escape($value);
		}
	}
}
adminer()->selectLinks($table_status, $set);

if (!$columns && support("table")) {
	echo "<p class='error'>" . lang(291) . "\n";
} else {
	echo "<form id='form'>\n";
	echo "<div hidden>";
	hidden_fields_get();
	echo (DB != "" ? input_hidden("db", DB) . (isset($_GET["ns"]) ? input_hidden("ns", $_GET["ns"]) : "") : ""); // not used in Editor
	echo input_hidden("select", $TABLE);
	echo "</div>\n";
	adminer()->selectColumnsPrint($select, $columns);
	adminer()->selectSearchPrint($where, $search_columns, $indexes, $table_status);
	adminer()->selectOrderPrint($order, $order_columns, $indexes);
	adminer()->selectLimitPrint($limit);
	if ($text_length !== null) {
		adminer()->selectLengthPrint($text_length);
	}
	adminer()->selectActionPrint($indexes);

	// the form carries a signature of the conditions, sending the form again confirms them also without Sec-Fetch-Site (old browsers, HTTP)
	$sql_conditions = array();
	foreach ((array) $_GET["where"] as $val) {
		if ($val["op"] == "SQL") {
			$sql_conditions[] = $val["val"];
		}
	}
	$sql_sig = ($sql_conditions && $_SERVER["HTTP_SEC_FETCH_SITE"] != "same-origin" ? hash_hmac('sha256', json_encode(array($TABLE, $sql_conditions)), $_SESSION["token"]) : "");
	echo ($sql_sig ? input_hidden("sql_sig", $sql_sig) : "");

	echo "</form>\n";

	if ($sql_sig && $_GET["sql_sig"] !== $sql_sig) {
		echo "<p class='error'>" . lang(128) . ' ' . lang(129) . "\n";
		page_footer();
		exit;
	}

	$page = $_GET["page"];
	$found_rows = null;
	if ($page == "last") {
		$found_rows = get_val(count_rows($TABLE, $where, $is_group, $group));
		$page = floor(max(0, intval($found_rows) - 1) / $limit);
	}

	$select2 = $select;
	$group2 = $group;
	if (!$select2) {
		$select2[] = "*";
		$convert_fields = convert_fields($columns, $fields, $select);
		if ($convert_fields) {
			$select2[] = substr($convert_fields, 2);
		}
	}
	foreach ($select as $key => $val) {
		$field = $fields[idf_unescape($val)];
		if ($field && ($as = convert_field($field))) {
			$select2[$key] = "$as AS $val";
		}
	}
	if (JUSH == "pgsql" || JUSH == "mssql") {
		// alias functions so that e.g. COUNT(DISTINCT a) and COUNT(*) don't collapse into a single 'count' column in fetch_assoc()
		foreach ((array) $_GET["columns"] as $key => $val) {
			if (isset($select2[$key]) && $val["fun"]) {
				$select2[$key] .= " AS " . idf_escape(apply_sql_function($val["fun"], ($val["col"] != "" ? $val["col"] : "*")));
			}
		}
	}
	if (!$is_group && $unselected) {
		foreach ($unselected as $key => $val) {
			$select2[] = idf_escape($key);
			if ($group2) {
				$group2[] = idf_escape($key);
			}
		}
	}
	$result = driver()->select($TABLE, $select2, $where, $group2, $order, $limit, $page, true);

	if (!is_object($result)) { // a query returning no result set can succeed, e.g. a multi-statement query in PostgreSQL
		echo "<p class='error'>" . (adminer()->error() ?: lang(32)) . "\n";
	} else {
		$email_fields = array();
		$rows = array();
		while ($row = $result->fetch_assoc()) {
			if ($page && JUSH == "oracle") {
				unset($row["RNUM"]);
			}
			$rows[] = $row;
		}

		// after Driver::select(), $_GET["next"] holds the cursor of the following page, "" if there is none
		$has_next = ($limit && (support("cursor") ? $_GET["next"] != "" : count($rows) >= $limit));
		if (is_ajax() && $has_next) {
			header("X-Next-Page: " . pagination_href($page + 1)); // the AJAX response contains only the rows so the link is not printed
		}

		if ($_GET["modify"] && $rows) { // without modify, the values are printed as links, only the checked checkboxes are sent
			$max_rows = max_input_vars(count($rows[0]) + 1, 20); // 1 - the checkbox of each row, 20 - the other inputs
			echo ($max_rows && count($rows) > $max_rows ? "<p class='error'>" . max_input_vars_error() . "\n" : "");
		}
		echo "<form method='post' enctype='multipart/form-data'" . on_upload_progress($upload_progress) . ">\n";

		// use count($rows) without LIMIT, COUNT(*) without grouping, FOUND_ROWS otherwise (slowest)
		if ($_GET["page"] != "last" && $limit && $group && $is_group && JUSH == "sql") {
			$found_rows = get_val(" SELECT FOUND_ROWS()"); // space to allow mysql.trace_mode
		}

		if (!$rows) {
			echo "<p class='message'>" . lang(22) . "\n";
		} else {
			$backward_keys = adminer()->backwardKeys($TABLE, $table_name);

			$result_columns = array(); // result column key => ["fun" => applied function, "col" => column the function is applied to]
			reset($select);
			foreach ($rows[0] as $key => $val) {
				if (!isset($unselected[$key])) {
					/** @var array{fun?:string, col?:string} */
					$val = idx($_GET["columns"], key($select)) ?: array();
					// $select is empty for SELECT * - the result column key is the column name
					$result_columns[$key] = array("fun" => $val["fun"], "col" => ($select ? $val["col"] : $key));
					next($select);
				}
			}

			echo "<div class='scrollable'>";
			echo "<table id='table' class='nowrap checkable odds'"
				. on('click', 'tableClick') . on('dblclick', 'tableClick') . on('keydown', 'editingKeydown') . ">\n";
			echo "<thead><tr>" . (!$group && $select
				? ""
				: "<td class='hover check sticky'><input type='checkbox' id='all-page' class='jsonly' title='" . lang(292) . "'" . on('click', 'formCheck', '^check') . ">");
			$names = array();
			$rank = 1;
			foreach ($result_columns as $key => $val) {
				$field = $fields[$val["col"]];
				$name = ($field ? adminer()->fieldName($field, $rank) : ($val["fun"] ? ($val["col"] != "" ? h($val["col"]) : "*") : h($key)));
				if ($name != "") {
					$rank++;
					$names[$key] = $name;
					$column = idf_escape($key);
					$href = remove_from_uri('(order|desc)[^=]*|page|next') . '&order[0]=' . url_escape($key); // next - the cursor is bound to the previous order
					$desc = "&desc[0]=1";
					$sort_column = preg_replace('~ DESC( NULLS LAST)?$~', '', $order[0]);
					$sorted = ($sort_column == $column || $sort_column == $key); // $sort_column == $key - COUNT(*)
					echo "<th id='th[" . h(bracket_escape($key)) . "]'" . ($sorted ? " aria-sort='" . ($sort_column == $order[0] ? "ascending" : "descending") . "'" : "") . ">";
					$fun = apply_sql_function(h($val["fun"]), $name);
					$sortable = isset($field["privileges"]["order"]) || $val["fun"];
					echo ($sortable ? "<a href='" . h($href . ($sorted && $sort_column == $order[0] ? $desc : '')) . "'>$fun</a>" : $fun);
					echo doc_link(array(JUSH => idx($field, "doc")));
					$menu = ($sortable ? "<a href='" . h($href . $desc) . "' title='" . lang(74) . "' class='text'> ↓</a>" : '');
					if (!$val["fun"] && isset($field["privileges"]["where"])) {
						$menu .= "<a href='#fieldset-search' title='" . lang(18) . "' class='text jsonly'" . on('click', 'selectSearch', $key) . "> =</a>";
					}
					echo ($menu ? "<span class='column'>$menu</span>" : "");
				}
			}

			$lengths = array();
			if ($_GET["modify"]) {
				foreach ($rows as $row) {
					foreach ($row as $key => $val) {
						$lengths[$key] = max($lengths[$key], min(40, utf8_length((string) $val)));
					}
				}
			}

			$highlights = array(); // column => regular expressions matching the searched values
			$highlight_nulls = array(); // column => true
			foreach ((array) $_GET["where"] as $val) {
				$val += array("col" => "", "op" => "", "val" => "");
				$col = $val["col"];
				$search = $val["val"];
				if (
					!is_array($search) // $search is an array in Editor for enum
					&& ($search != "" || preg_match('~NULL$~', $val["op"]))
					&& (!$val["op"] || in_array($val["op"], adminer()->operators($table_status)))
				) {
					$like = strtr(preg_quote($search), array("%" => ".*?", "_" => "."));
					$patterns = array("LIKE %%" => $like, "ILIKE %%" => $like, "REGEXP" => $search)
						+ (JUSH == "pgsql" ? array("~" => $search, "~*" => $search) : array()) // ~ in IGDB is not a regular expression
						+ ($col != "" ? array() : array( // the other operators would highlight the whole column
							"=" => '^' . preg_quote($search) . '\z',
							"IN" => '^(?:' . implode("|", array_map('preg_quote', array_map('trim', explode(",", $search)))) . ')\z',
							"LIKE" => "^$like\\z",
							"ILIKE" => "^$like\\z",
							"FIND_IN_SET" => '(?<=^|,)' . preg_quote($search) . '(?=,|\z)',
						));
					foreach (($col != "" ? array($col => $fields[$col]) : $fields) as $name => $field) {
						if ($col != "" || is_searchable($field, $val)) {
							$op = $val["op"] ?: (!preg_match('~' . text_type() . '~', $field["type"]) ? "IN" : (preg_match('~%~', $search) ? "LIKE" : "LIKE %%")); // Editor
							if (isset($patterns[$op])) {
								$ci = preg_match('~^ILIKE|\*$~', $op) || ($op != "~" && preg_match('~^(sql|mssql|sqlite)$~', JUSH)); // ~* is case-insensitive in PostgreSQL
								$highlights[$name][] = "(?" . ($ci ? "i" : "") . ":$patterns[$op])";
							} elseif ($op == "IS NULL" && $col == "") {
								$highlight_nulls[$name] = true;
							}
						}
					}
				}
			}

			echo ($backward_keys ? "<th>" . lang(293) : "") . "<tbody>\n";
			$text_href = h(remove_from_uri("text_length") . "&text_length=");
			if (is_ajax()) {
				ob_end_clean();
			}

			foreach (adminer()->rowDescriptions($rows, $foreign_keys) as $n => $row) {
				$unique_array = unique_array($rows[$n], $indexes);
				$has_key = ($unique_array || $is_group); // the grouped columns identify the row
				if (!$unique_array) {
					$unique_array = array();
					foreach ($rows[$n] as $key => $val) {
						// the columns added to identify the row are not in $result_columns, they never have a function
						if (!in_array(idx(idx($result_columns, $key, array()), "fun"), driver()->grouping)) {
							$unique_array[$key] = $val;
						}
					}
				}
				$unique_idf = "";
				$i = 0;
				foreach ($unique_array as $key => $val) {
					$result_column = idx($result_columns, $key, array()); // the columns added to identify the row are not selected
					if ($select && $result_column && !isset($fields[$result_column["col"]])) {
						continue; // an expression typed by a plugin can't identify the row
					}
					$fun = idx($result_column, "fun", "");
					$col = ($fun ? $result_column["col"] : $key);
					$field = (array) $fields[$col];
					$is_binary = is_blob($field); // binary and varbinary are converted to hexadecimal so they are not shortened
					if (!$fun && strlen($val) > 64 && driver()->md5(idf_escape($col), $field)) {
						$fun = "md5"; // the value is too long for the URL
						$val = md5($is_binary ? (string) driver()->value($val, $field) : $val); // value() decodes bytea in PostgreSQL
					}
					if ($fun) {
						// indexed, the same column can be selected with two functions; the value is omitted if it is NULL
						$unique_idf .= "&fun[$i]=" . url_escape($fun) . "&col[$i]=" . url_escape($col) . ($val !== null ? "&val[$i]=" . url_escape($val === false ? "f" : $val) : "");
						$i++;
					} else {
						$unique_idf .= "&" . ($val !== null
							? "where[" . url_escape(bracket_escape($col)) . "]=" . url_escape($val === false ? "f" : $val)
							: "null[]=" . url_escape($col)
						);
					}
				}

				// the row is named by its displayed key cells or by its first cell
				$idf = bracket_escape($unique_idf);
				$label_id = function ($key) use ($idf) {
					$id = "val[$idf][" . bracket_escape($key) . "]";
					return (preg_match('~\s~', $id) ? "" : h($id)); // whitespace would separate the ids in aria-labelledby
				};
				$label_ids = array_filter(array_map($label_id, ($has_key ? array_keys(array_intersect_key($unique_array, $names)) : array())));
				if (!$label_ids && $names) {
					$label_ids = array_filter(array($label_id(key($names))));
				}
				$label_ids = implode(" ", $label_ids);

				echo "<tr>" . (!$group && $select ? "" : "<td class='hover check sticky'>"
					. ($is_group || information_schema(DB) ? "" : "<a href='" . h(ME . "edit=" . url_escape($TABLE) . $unique_idf) . "' class='edit'"
						. ($label_ids ? " id='edit-$n' aria-labelledby='edit-$n $label_ids'" : "") . ">" . lang(294) . "</a> ")
					. checkbox("check[]", substr($unique_idf, 1), in_array(substr($unique_idf, 1), (array) $_POST["check"]), "", "", "", $label_ids)
				);

				foreach ($row as $key => $val) {
					if (isset($names[$key])) {
						$fun = $result_columns[$key]["fun"];
						$col = $result_columns[$key]["col"];
						$field = (array) $fields[$key];
						if ($val != "" && (!isset($email_fields[$key]) || $email_fields[$key] != "")) {
							$email_fields[$key] = (is_mail($val) ? $names[$key] : ""); //! filled e-mails can be contained on other pages
						}

						$link = "";
						if (is_blob($field) && $val != "") {
							$link = ME . 'download=' . url_escape($TABLE) . '&field=' . url_escape($key) . $unique_idf;
						}
						if (!$link && $val !== null) { // link related items
							foreach ((array) $foreign_keys[$key] as $foreign_key) {
								if (count($foreign_keys[$key]) == 1 || end($foreign_key["source"]) == $key) {
									$link = "";
									foreach ($foreign_key["source"] as $i => $source) {
										$link .= where_link($i, $foreign_key["target"][$i], $rows[$n][$source]);
									}
									// InnoDB supports non-UNIQUE keys
									$link = ($foreign_key["db"] != "" ? preg_replace('~&db=[^&]*~', "&db=" . url_escape($foreign_key["db"]), ME) : ME)
										. 'select=' . url_escape($foreign_key["table"]) . $link;
									if ($foreign_key["ns"] != "") {
										$link = preg_replace('~&ns=[^&]*~', "&ns=" . url_escape($foreign_key["ns"]), $link);
									}
									if (count($foreign_key["source"]) == 1) {
										break;
									}
								}
							}
						}
						if ($fun == "count" && $col == "") { // COUNT(*)
							$link = ME . "select=" . url_escape($TABLE);
							$i = 0;
							foreach ((array) $_GET["where"] as $v) {
								if (!array_key_exists($v["col"], $unique_array)) {
									$link .= where_link($i++, $v["col"], $v["val"], $v["op"]);
								}
							}
							foreach ($unique_array as $k => $v) {
								if (idx(idx($result_columns, $k, array()), "fun")) {
									$link = ""; // a search condition can't apply a function so the rows of the group can't be found
									break;
								}
								$link .= where_link($i++, $k, $v);
							}
						}

						$html = select_value($val, $link, $field, $text_length, ($fun ? array() : idx($highlights, $key, array())));
						if ($val === null && !$fun && isset($highlight_nulls[$key])) {
							$html = "<mark>$html</mark>";
						}
						// PHP decodes the parameter name once and then parses the brackets, the identifier must not contain any
						$idf = bracket_escape($unique_idf);
						$id = h("val[$idf][" . bracket_escape($key) . "]");
						$posted = idx(idx($_POST["val"], $idf), bracket_escape($key));
						$update = idx($field["privileges"], "update") && !is_identity_always($field);
						$edit_val = $rows[$n][$key]; // $val can be replaced by rowDescriptions()
						$editable = !is_array($row[$key]) && !is_blob($field) && is_utf8($edit_val) && !$fun && !$field["generated"] && $update;
						$type = ($fun == "min" || $fun == "max" ? $fields[$col]["type"] : $field["type"]);
						$text = preg_match('~text|json|lob~', $type);
						$is_number = preg_match(number_type(), $type) || preg_match('~^(avg|ceil|char_length|count|count distinct|floor|len|length|round|sum|time_to_sec)$~', $fun);
						echo "<td id='$id'" . ($is_number && ($val === null || is_numeric(strip_tags($html)) || $type == "money") ? " class='number'" : "");
						if (($_GET["modify"] && $editable && $edit_val !== null) || $posted !== null) {
							$h_value = h($posted !== null ? $posted : $edit_val);
							echo ">" . ($text
								? "<textarea name='$id' cols='30' rows='" . (substr_count($edit_val, "\n") + 1) . "'>\n$h_value</textarea>" // \n to preserve the leading newline
								: "<input name='$id' value='$h_value' size='$lengths[$key]'>"
							);
						} else {
							$long = (strpos($html, "<i>…</i>") !== false); // at 0 with text_length=0
							if ($long && !$fun && $field && $val === $edit_val) {
								// out of the wrapping elements - a link can't be nested in the link to a related item, syntax highlighting rewrites <code>
								$html = preg_replace('~<i>…</i>((</\w+>)*)$~', "\\1<a href='" . addcslashes($text_href, '\\$') . "'" . on('click', 'selectLoadText') . ">…</a>", $html);
							}
							$edit_text = adminer()->editVal($edit_val, $field); // processInput() converts it back
							echo ($update
								? " data-text='" . ($long ? 2 : ($text ? 1 : 0)) . "'"
									. ($editable ? "" : " data-warning='" . lang(295) . "'")
									// the displayed text differs from the value if it is NULL, a description or if a plugin changes it in selectVal(), long text is loaded by AJAX
									. ($editable && !$long && html_entity_decode(strip_tags($html), ENT_QUOTES, "UTF-8") !== $edit_text
										? " data-value='" . h($edit_text) . "'"
										: ""
									)
								: ""
							) . ">$html";
						}
					}
				}

				if ($backward_keys) {
					echo "<td>";
				}
				adminer()->backwardKeysPrint($backward_keys, $rows[$n]);
				echo "</tr>\n"; // close to allow white-space: pre
			}

			if (is_ajax()) {
				exit;
			}
			echo "</table>\n";
			echo "</div>\n";
		}

		if (!is_ajax()) {
			$adminer_import = get_settings("adminer_import");

			if ($rows || $page || $has_next) { // $has_next - a cursor driver can return no rows on the first page
				$exact_count = true;
				if ($_GET["page"] != "last") {
					if (!$limit || (count($rows) < $limit && ($rows || !$page))) {
						$found_rows = ($page ? $page * $limit : 0) + count($rows);
					} elseif (JUSH != "sql" || !$is_group) {
						$found_rows = ($is_group ? null : found_rows($table_status, $where));
						$exact_count = !driver()->hasEstimatedRows();
						if ($found_rows === null || (!$exact_count && $found_rows < max(1e4, 2 * ($page + 1) * $limit))) {
							// slow with big tables
							$found_rows = first(slow_query(count_rows($TABLE, $where, $is_group, $group)));
							$exact_count = true;
						}
					}
				}

				if (!support("cursor")) { // the number of the following rows is known
					$has_next = (($found_rows === false ? count($rows) + 1 : $found_rows - $page * $limit) > $limit);
				}

				$pagination = ($limit && ($has_next || $page));
				if ($pagination) {
					echo ($has_next
						? '<p><a href="' . h(pagination_href($page + 1)) . '" class="loadmore"'
							. on('click', 'selectLoadMore', lang(296)) . '>'
							. lang(297) . '</a>'
						: ''
					);
					echo "\n";
				}

				echo "<div class='footer'><div>\n";
				if ($pagination) {
					// display first, previous 4, next 4 and last page
					$max_page = ($found_rows === false
						? $page + ($rows ? (count($rows) >= $limit ? 2 : 1) : 0)
						: floor(($found_rows - 1) / $limit)
					);
					echo "<fieldset><legend>" . lang(298) . "</legend>";
					if (!support("cursor")) {
						echo pagination(0, $page) . ($page > 5 ? " …" : "");
						for ($i = max(1, $page - 4); $i < min($max_page, $page + 5); $i++) {
							echo pagination($i, $page);
						}
						if ($max_page > 0) {
							echo ($page + 5 < $max_page ? " …" : "");
							echo ($exact_count && $found_rows !== false
								? pagination($max_page, $page)
								: " <a href='" . h(remove_from_uri("page") . "&page=last") . "' title='~$max_page'>" . lang(299) . "</a>"
							);
						}
					} else { // only the existence of the following page is known
						echo pagination(0, $page) . ($page > 1 ? " …" : "");
						echo ($page ? pagination($page, $page) : "");
						echo ($has_next ? pagination($page + 1, $page) . " …" : "");
					}
					echo "</fieldset>\n";
				}

				echo "<fieldset>";
				echo "<legend>" . lang(300) . "</legend>";
				$display_rows = ($exact_count ? "" : "~ ") . $found_rows;
				$label = ($found_rows !== false ? ($exact_count ? "" : "~ ") . lang(184, $found_rows) : "");
				echo checkbox("all", 1, 0, $label, on('click', 'countRows', $display_rows)) . "\n";
				echo "</fieldset>\n";

				if (adminer()->selectCommandPrint()) {
					?>
<fieldset<?php echo ($_GET["modify"] ? '' : " title='" . lang(185) . "'"); ?>>
<legend><a href='<?php echo h($_GET["modify"] ? remove_from_uri("modify") : relative_uri() . "&modify=1"); ?>'><?php echo lang(301); ?></a></legend><div>
<input type='submit' id='save' value='<?php echo lang(24); ?>'<?php echo ($_GET["modify"] || $_POST["val"] ? '' : " class='jsonly' disabled"); ?>>
</div></fieldset>

<fieldset><legend><?php echo lang(154); ?> <span id="selected"></span></legend><div>
<input type='submit' name='edit' value='<?php echo lang(20); ?>'>
<?php echo (support("sql") ? "<input type='submit' name='clone' value='" . lang(286) . "'>\n" : ""); // uses INSERT SELECT ?>
<input type='submit' name='delete' value='<?php echo lang(28); ?>'<?php echo confirm(); ?>>
</div></fieldset>
<?php
				}

				$format = adminer()->dumpFormat();
				foreach ((array) $_GET["columns"] as $column) {
					if ($column["fun"] || ($column["col"] != "" && !isset($fields[$column["col"]]))) { // an expression typed by a plugin has no column to insert into
						unset($format['sql']);
						break;
					}
				}
				if ($format) {
					print_fieldset("export", lang(91) . " <span id='selected2'></span>");
					$output = adminer()->dumpOutput();
					echo ($output ? html_select("output", $output, $adminer_import["output"]) . " " : "");
					echo html_select("format", $format, $adminer_import["format"]);
					echo " <input type='submit' name='export' value='" . lang(91) . "'>\n";
					echo "</div></fieldset>\n";
				}

				adminer()->selectEmailPrint(array_filter($email_fields, 'strlen'), $columns);
				echo "</div></div>\n";
			}

			if (adminer()->selectImportPrint()) {
				echo "<p>";
				echo "<a href='#import' class='toggle'>" . lang(90) . "</a>";
				echo "<span id='import'" . ($_POST["import"] ? "" : " class='hidden'") . ">: ";
				echo ($upload_progress ? input_hidden(ini_get("session.upload_progress.name"), $upload_progress) : "");
				echo file_input(" name='csv_file'", " "
					. html_select("separator", array("csv" => "CSV,", "csv;" => "CSV;", "tsv" => "TSV"), $adminer_import["format"])
					. " <input type='submit' name='import' value='" . lang(90) . "'>"
					. ($upload_progress ? " <progress class='jsonly hidden' max='1' value='0'></progress>" : ""))
				;
				echo "</span>";
			}

			echo input_token();
			echo "</form>\n";
			echo (!$group && $select ? "" : script("tableCheck();"));
		}
	}
}

if (is_ajax()) {
	ob_end_clean();
	exit;
}

} elseif (isset($_GET["variables"])) {
	?>
<?php
$status = isset($_GET["status"]);
page_header($status ? lang(97) : lang(96));

$variables = ($status ? adminer()->showStatus() : adminer()->showVariables());
if (!$variables) {
	echo "<p class='message'>" . lang(22) . "\n";
} else {
	echo "<table>\n";
	foreach ($variables as $row) {
		echo "<tr>";
		$key = array_shift($row);
		echo "<th><code class='jush-" . JUSH . ($status ? "status" : "set") . "'>" . h($key) . "</code>";
		foreach ($row as $val) {
			echo "<td>" . nl_br(h($val));
		}
	}
	echo "</table>\n";
}

} elseif (isset($_GET["script"])) {
	?>
<?php
header("Content-Type: application/json; charset=utf-8");

if ($_GET["script"] == "db") {
	$sums = array("Data_length" => 0, "Index_length" => 0, "Data_free" => 0);
	foreach (table_status() as $name => $table_status) {
		json_row("Comment-$name", h($table_status["Comment"]) . ($table_status["Error"] ? " <span class='error'>" . h($table_status["Error"]) . "</span>" : ""));
		if (!is_view($table_status) || preg_match('~materialized~i', $table_status["Engine"])) {
			foreach (array("Engine", "Collation") as $key) {
				json_row("$key-$name", h($table_status[$key]));
			}
			foreach (array_keys($sums + array("Auto_increment" => 0, "Rows" => 0)) as $key) {
				if (array_key_exists($key, $table_status)) {
					json_row("$key-$name", format_status($table_status, $key));
				}
				if ($table_status[$key] != "" && isset($sums[$key])) {
					// ignore innodb_file_per_table because it is not active for tables created before it was enabled
					$sums[$key] += ($table_status["Engine"] != "InnoDB" || $key != "Data_free" ? $table_status[$key] : 0);
				}
			}
		}
	}
	if (function_exists('Adminer\db_status')) {
		$sums = db_status();
	}
	foreach ($sums as $key => $val) {
		json_row("sum-$key", adminer()->formatSizeValue($val));
	}
	json_row("");

} else { // connect
	foreach (count_tables(adminer()->databases(false)) as $db => $val) {
		json_row("tables-$db", format_number($val));
		json_row("size-$db", db_size($db));
	}
	json_row("");
}

exit; // don't print footer

} else {
	?>
<?php
if (!isset($_GET["select"]) && support("single_table")) { // there is nothing to choose from, take the user to the only table
	$tables = tables_list();
	if ($tables) {
		redirect(ME . (support("table") ? "table=" : "select=") . url_escape(key($tables)));
	}
}
$me = ME . (isset($_GET["select"]) ? "select=&" : ""); // an empty select= is this page in a driver with a single table, ME doesn't carry it

$tables_views = array_merge((array) $_POST["tables"], (array) $_POST["views"]);

if ($tables_views && !$error && !$_POST["search"]) {
	$result = true;
	$message = "";
	if (JUSH == "sql" && $_POST["tables"] && count($_POST["tables"]) > 1 && ($_POST["drop"] || $_POST["truncate"] || $_POST["copy"])) {
		queries("SET foreign_key_checks = 0"); // allows to truncate or drop several tables at once
	}

	if ($_POST["truncate"]) {
		if ($_POST["tables"]) {
			$result = truncate_tables($_POST["tables"]);
		}
		$message = lang(302);
	} elseif ($_POST["move"]) {
		$result = move_tables((array) $_POST["tables"], (array) $_POST["views"], $_POST["target"]);
		$message = lang(303);
	} elseif ($_POST["copy"]) {
		$result = copy_tables((array) $_POST["tables"], (array) $_POST["views"], $_POST["target"]);
		$message = lang(304);
	} elseif ($_POST["drop"]) {
		if ($_POST["views"]) {
			$result = drop_views($_POST["views"]);
		}
		if ($result && $_POST["tables"]) {
			$result = drop_tables($_POST["tables"]);
		}
		$message = lang(305);
	} elseif (JUSH == "sqlite" && $_POST["check"]) {
		foreach ((array) $_POST["tables"] as $table) {
			foreach (get_rows("PRAGMA integrity_check(" . q($table) . ")") as $row) {
				$message .= "<b>" . h($table) . "</b>: " . h($row["integrity_check"]) . "<br>";
			}
		}
	} elseif (JUSH == "mssql" && $_POST["check"]) {
		foreach ((array) $_POST["tables"] as $table) {
			foreach (get_rows("DBCC CHECKTABLE (" . q(table($table)) . ") WITH TABLERESULTS") as $row) {
				$message .= "<b>" . h($table) . "</b>: " . h($row["MessageText"]) . "<br>";
			}
		}
	} elseif (JUSH != "sql") {
		$result = (JUSH == "sqlite"
			? queries("VACUUM")
			: apply_queries("VACUUM" . ($_POST["optimize"] ? " ANALYZE" : ""), (array) $_POST["tables"])
		);
		$message = lang(306);
	} elseif (!$_POST["tables"]) {
		$message = lang(19);
	} elseif (
		$result = queries(($_POST["optimize"] ? "OPTIMIZE" : ($_POST["check"] ? "CHECK" : ($_POST["repair"] ? "REPAIR" : "ANALYZE")))
			. " TABLE " . implode(", ", array_map('Adminer\idf_escape', $_POST["tables"])))
	) {
		while ($row = $result->fetch_assoc()) {
			$message .= "<b>" . h($row["Table"]) . "</b>: " . h($row["Msg_text"]) . "<br>";
		}
	}

	queries_redirect(relative_uri(), $message, $result);
}

page_header(($_GET["ns"] == "" ? lang(17) . ": " . h(DB) : lang(16) . ": " . h($_GET["ns"])), $error, true);

if (adminer()->homepage()) {
	if ($_GET["ns"] !== "") {
		if (support("scheme") && support("comment")) {
			$comment = schema_comment($_GET["ns"]);
			if ($comment != "") {
				echo "<p class='nowrap'>" . lang(66) . ": " . adminer()->commentValue('SCHEMA', $comment) . "\n";
			}
		}
		$order = $_GET["order"];
		$full = ($order || support("fast_status")); // whether to print the full table_status() without a background request
		echo "<div>\n";
		echo "<h3 id='tables-views'>" . lang(307) . "</h3>\n";
		$tables_list = ($full ? table_status() : tables_list());
		$filter = $_GET["filter"]; // sent by the Ctrl+K box without JavaScript
		if ($filter != "") {
			foreach ($tables_list as $table => $status) {
				if (stripos("$table", $filter) === false) {
					unset($tables_list[$table]);
				}
			}
		}
		if (!$tables_list) {
			echo "<p class='message'>" . lang(19) . "\n";
		} else {
			echo "<form method='post'>\n";
			if (support("table")) {
				echo "<fieldset><legend>" . lang(15) . " <span id='selected2'></span></legend><div>";
				$op = idx($_POST, "op", JUSH == "elastic" ? "should" : "LIKE %%");
				echo html_select("op", adminer()->operators(), $op);
				$query = ($_POST ? $_POST["query"] : $_GET["query"]); // GET is used by the Ctrl+K box
				echo " <input type='search' name='query' value='" . h($query != "" ? $query : $filter) . "'" . on('keydown', 'submitKeydown', 'search') . ">";
				echo " <input type='submit' name='search' value='" . lang(18) . "'>\n";
				echo "</div></fieldset>\n";
				if (!$error && (!$_POST || $_POST["search"]) && $query != "") {
					search_tables($query, $op);
				}
			}
			echo "<div class='scrollable'>\n";
			echo "<table class='nowrap checkable odds'" . on('click', 'tableClick') . on('dblclick', 'tableClick') . ">\n";
			echo '<thead><tr>';
			echo '<td class="hover"><input id="check-all" type="checkbox" class="jsonly" title="' . lang(178) . '"' . on('click', 'formCheck', '^(tables|views)\[') . '>';
			// without $order, the tables are sorted by name, except in SQLite and MongoDB which put the sqlite_ and system. tables last
			echo '<th class="sticky"' . (!$order && !preg_match('~^(sqlite|mongo)$~', JUSH) ? " aria-sort='ascending'" : '') . '><a href="' . h(substr($me, 0, -1)) . '">' . lang(159) . '</a>';
			$columns = array("Engine" => array(lang(308) . doc_link(array('sql' => 'storage-engines.html'))));
			$collations = collations();
			if ($collations) {
				$columns["Collation"] = array(lang(150) . doc_link(array('sql' => 'charset-charsets.html', 'mariadb' => 'supported-character-sets-and-collations/')));
			}
			if (function_exists('Adminer\alter_table')) {
				$columns["Data_length"] = array(
					lang(309) . doc_link(array('sql' => 'show-table-status.html', 'pgsql' => 'functions-admin.html#FUNCTIONS-ADMIN-DBOBJECT', 'oracle' => 'refrn/ALL_TABLES.html')),
					"create",
					lang(60),
				);
			}
			if (support("indexes")) {
				$columns["Index_length"] = array(
					lang(310) . doc_link(array('sql' => 'show-table-status.html', 'pgsql' => 'functions-admin.html#FUNCTIONS-ADMIN-DBOBJECT')),
					"indexes",
					lang(162),
				);
			}
			$columns["Data_free"] = array(lang(311) . doc_link(array('sql' => 'show-table-status.html')), "edit", lang(61));
			if (function_exists('Adminer\alter_table')) {
				$columns["Auto_increment"] = array(
					lang(67) . doc_link(array('sql' => 'example-auto-increment.html', 'mariadb' => 'auto_increment/')),
					"auto_increment=1&create",
					lang(60),
				);
			}
			$columns["Rows"] = array(
				lang(312) . doc_link(array('sql' => 'show-table-status.html', 'pgsql' => 'catalog-pg-class.html#CATALOG-PG-CLASS', 'oracle' => 'refrn/ALL_TABLES.html')),
				"select",
				lang(57),
			);
			if (support("comment")) {
				$columns["Comment"] = array(
					lang(66) . doc_link(array('sql' => 'show-table-status.html', 'pgsql' => 'functions-info.html#FUNCTIONS-INFO-COMMENT-TABLE', 'cockroach' => 'comment-on')),
				);
			}
			$asc_columns = array('Engine', 'Collation', 'Comment'); // the other columns are sorted descending
			foreach ($columns as $key => $column) {
				echo "<th" . ($order == $key ? " aria-sort='" . (in_array($key, $asc_columns) ? "ascending" : "descending") . "'" : "")
					. "><a href='" . h($me) . "order=$key'>$column[0]</a>"
				;
			}
			echo "<tbody>\n";

			if ($order) {
				uasort($tables_list, function ($a, $b) use ($order, $asc_columns) {
					$return = ($a[$order] < $b[$order] ? -1 : ($a[$order] > $b[$order] ? 1 : 0)); // <=> available since PHP 7.1
					return (in_array($order, $asc_columns) ? $return : -$return);
				});
			}

			$tables = 0;
			$sums = array("Data_length" => 0, "Index_length" => 0, "Data_free" => 0);
			$i = 0;
			foreach ($tables_list as $name => $status) {
				$view = ($full ? is_view($status) : $status !== null && !preg_match('~table|sequence~i', $status));
				$status = ($full ? $status : array('Engine' => $status));
				$id = "table-" . ($i++);
				echo '<tr><td class="hover">' . checkbox(($view ? "views[]" : "tables[]"), $name, in_array("$name", $tables_views, true), "", "", "", $id); // "$name" to check numeric table names
				echo '<th class="sticky">' . (support("table") || support("indexes")
					? "<a href='" . h(ME) . "table=" . url_escape($name) . "' title='" . lang(58) . "' id='$id'>" . h($name) . '</a>'
					: h($name)
				);
				if ($view && !preg_match('~materialized~i', $status['Engine'])) {
					$title = lang(158);
					echo '<td colspan="' . (count($columns) - (support("comment") ? 2 : 1)) . '">'
						. (support("view") ? "<a href='" . h(ME) . "view=" . url_escape($name) . "' title='" . lang(59) . "'>$title</a>" : $title);
					echo "<td align='right'><a href='" . h(ME) . "select=" . url_escape($name) . "' title='" . lang(57) . "'>?</a>";
					if (support("comment")) {
						echo '<td>' . h($status['Comment']);
					}
				} else {
					if ($full) {
						foreach (array_keys($sums) as $key) {
							// ignore innodb_file_per_table because it is not active for tables created before it was enabled
							$sums[$key] += ($status["Engine"] != "InnoDB" || $key != "Data_free" ? idx($status, $key) : 0);
						}
					}
					foreach ($columns as $key => $column) {
						$id = " id='$key-" . h($name) . "'";
						echo ($column[1]
							? "<td align='right'>" . ($key == "Index_length" && $status["invalid_index"] ? "<span class='error'>INVALID</span> " : "")
								. "<a href='" . h(ME . "$column[1]=") . url_escape($name) . "'$id title='$column[2]'>" . format_status($status, $key) . "</a>"
							: "<td$id>" . h(idx($status, $key, '?')) . ($key == "Comment" && $status["Error"] ? " <span class='error'>" . h($status["Error"]) . "</span>" : "")
						);
					}
					$tables++;
				}
				echo "\n";
			}

			echo "<tr><td class='hover'><th class='sticky'>" . lang(287, count($tables_list));
			echo "<td>" . h(JUSH == "sql" ? get_val("SELECT @@default_storage_engine") : "");
			echo ($collations ? "<td>" . h(db_collation(DB, $collations)) : '');
			if ($full && function_exists('Adminer\db_status')) {
				$sums = db_status();
			}
			foreach ($sums as $key => $sum) {
				echo ($columns[$key] ? "<td align='right' id='sum-$key'>" . ($full ? adminer()->formatSizeValue($sum) : "") : "");
			}
			echo "\n";

			echo "</table>\n";
			echo ($full ? '' : script("ajaxSetHtml('" . js_escape(ME) . "script=db');"));
			echo "</div>\n";
			if (!information_schema(DB)) {
				$vacuum = "<input type='submit' value='" . lang(313) . "'" . on_help("VACUUM") . "> ";
				$optimize = "<input type='submit' name='optimize' value='" . lang(314) . "'" . on_help(JUSH == "sql" ? "OPTIMIZE TABLE" : "VACUUM ANALYZE") . "> ";
				$print = (JUSH == "sqlite" ? $vacuum . "<input type='submit' name='check' value='" . lang(315) . "'" . on_help("PRAGMA integrity_check") . "> "
				: (JUSH == "pgsql" ? $vacuum . $optimize
				: (JUSH == "mssql" ? "<input type='submit' name='check' value='" . lang(315) . "'" . on_help("DBCC CHECKTABLE") . "> "
				: (JUSH == "sql" ? "<input type='submit' value='" . lang(316) . "'" . on_help("ANALYZE TABLE") . "> "
					. $optimize
					. "<input type='submit' name='check' value='" . lang(315) . "'" . on_help("CHECK TABLE") . "> "
					. "<input type='submit' name='repair' value='" . lang(317) . "'" . on_help("REPAIR TABLE") . "> "
				: ""))))
				. (function_exists('Adminer\truncate_tables')
					? "<input type='submit' name='truncate' value='" . lang(318) . "'" . confirm()
						. on_help(JUSH == "sqlite" ? "DELETE" : "TRUNCATE" . (JUSH == "pgsql" ? "" : " TABLE")) . "> "
					: "")
				. (function_exists('Adminer\drop_tables') ? "<input type='submit' name='drop' value='" . lang(155) . "'" . confirm() . on_help("DROP TABLE") . ">" : "");
				echo ($print ? "<div class='footer'><div>\n<fieldset><legend>" . lang(154) . " <span id='selected'></span></legend><div>$print\n</div></fieldset>\n" : "");

				$databases = (support("scheme") ? adminer()->schemas() : adminer()->databases());
				if (count($databases) != 1 && function_exists('Adminer\move_tables')) {
					echo "<fieldset><legend>" . lang(319) . " <span id='selected3'></span></legend><div>";
					$db = (isset($_POST["target"]) ? $_POST["target"] : (support("scheme") ? $_GET["ns"] : DB));
					echo ($databases ? html_select("target", $databases, $db) : '<input name="target" value="' . h($db) . '" autocapitalize="off">');
					echo "</label> <input type='submit' name='move' value='" . lang(141) . "'>";
					echo (support("copy") ? " <input type='submit' name='copy' value='" . lang(29) . "'> " . checkbox("overwrite", 1, $_POST["overwrite"], lang(320)) : "");
					echo "</div></fieldset>\n";
				}
				echo "<input type='hidden' name='all' value=''" . on('click', 'countTables', $tables) . ">\n"; // used by trCheck()
				echo input_token();
				echo "</div></div>\n";
			}
			echo "</form>\n";
			echo script("tableCheck();");
		}

		echo (function_exists('Adminer\alter_table') ? "<p class='links hover'><a href='" . h(ME) . "create='>" . lang(92) . "</a>\n" : '');
		echo (support("view") ? "<a href='" . h(ME) . "view='>" . lang(93) . "</a>\n" : "");
		echo "</div>\n";

		if (support("routine")) {
			echo "<div>\n";
			echo "<h3 id='routines'>" . lang(87) . "</h3>\n";
			$routines = routines();
			if ($routines) {
				echo "<table class='odds'>\n";
				echo '<thead><tr><th>' . lang(219) . '<th>' . lang(65) . '<th>' . lang(257) . "<td class='hover'><tbody>\n";
				foreach ($routines as $i => $row) {
					$id = "routine-$i";
					$name = ($row["SPECIFIC_NAME"] == $row["ROUTINE_NAME"] ? "" : "&name=" . url_escape($row["ROUTINE_NAME"])); // not computed on the pages to be able to print the header first
					echo '<tr>';
					echo "<th id='$id'><a href=\"" . h(ME . ($row["ROUTINE_TYPE"] != "PROCEDURE" ? 'callf=' : 'call=') . url_escape($row["SPECIFIC_NAME"]) . $name) . '"'
						. ' title="' . ($row["DTD_IDENTIFIER"] == "trigger" ? lang(169) : lang(229)) . '">' . h($row["ROUTINE_NAME"]) . '</a>'
					;
					echo '<td>' . h($row["ROUTINE_TYPE"]);
					echo '<td>' . h($row["DTD_IDENTIFIER"]);
					echo '<td class="hover"><a href="' . h(ME . ($row["ROUTINE_TYPE"] != "PROCEDURE" ? 'function=' : 'procedure=') . url_escape($row["SPECIFIC_NAME"]) . $name) . '"'
						. " id='$id-alter' aria-labelledby='$id-alter $id'>" . lang(165) . "</a>";
				}
				echo "</table>\n";
			}
			echo '<p class="links hover">'
				. (support("procedure") ? '<a href="' . h(ME) . 'procedure=">' . lang(256) . '</a>' : '')
				. '<a href="' . h(ME) . 'function=">' . lang(255) . "</a>\n"
			;
			echo "</div>\n";
		}

		if (support("sequence")) {
			echo "<div>\n";
			echo "<h3 id='sequences'>" . lang(88) . "</h3>\n";
			// not information_schema.sequences which omits the sequences of identity columns
			$sequences = get_vals("SELECT relname FROM pg_class WHERE relkind = 'S' AND relnamespace = " . driver()->nsOid . " ORDER BY relname");
			if ($sequences) {
				echo "<table class='odds'>\n";
				echo "<thead><tr><th>" . lang(219) . "<tbody>\n";
				foreach ($sequences as $val) {
					echo "<tr><th><a href='" . h(ME) . "sequence=" . url_escape($val) . "'>" . h($val) . "</a>\n";
				}
				echo "</table>\n";
			}
			echo "<p class='links hover'><a href='" . h(ME) . "sequence='>" . lang(262) . "</a>\n";
			echo "</div>\n";
		}

		if (support("type")) {
			echo "<div>\n";
			echo "<h3 id='user-types'>" . lang(0) . "</h3>\n";
			$user_types = types();
			if ($user_types) {
				echo "<table class='odds'>\n";
				echo "<thead><tr><th>" . lang(219) . "<tbody>\n";
				foreach ($user_types as $val) {
					echo "<tr><th><a href='" . h(ME) . "type=" . url_escape($val) . "'>" . h($val) . "</a>\n";
				}
				echo "</table>\n";
			}
			echo "<p class='links hover'><a href='" . h(ME) . "type='>" . lang(267) . "</a>\n";
			echo "</div>\n";
		}

		if (support("event")) {
			echo "<div>\n";
			echo "<h3 id='events'>" . lang(89) . "</h3>\n";
			$rows = get_rows("SHOW EVENTS");
			if ($rows) {
				echo "<table>\n";
				echo "<thead><tr><th>" . lang(219) . "<th>" . lang(321) . "<th>" . lang(247) . "<th>" . lang(248) . "<td class='hover'><tbody>\n";
				foreach ($rows as $i => $row) {
					$id = "event-$i";
					echo "<tr>";
					echo "<th id='$id'>" . h($row["Name"]);
					echo "<td>" . ($row["Execute at"]
						? lang(322) . "<td>" . h($row["Execute at"])
						: lang(249) . " " . h($row["Interval value"]) . " " . h($row["Interval field"]) . "<td>" . h($row["Starts"]));
					echo "<td>" . h($row["Ends"]);
					echo '<td class="hover"><a href="' . h(ME) . 'event=' . url_escape($row["Name"]) . "\" id='$id-alter' aria-labelledby='$id-alter $id'>" . lang(165) . '</a>';
				}
				echo "</table>\n";
				$event_scheduler = get_val("SELECT @@event_scheduler");
				if ($event_scheduler && $event_scheduler != "ON") {
					echo "<p class='error'><code class='jush-sqlset'>event_scheduler</code>: " . h($event_scheduler) . "\n";
				}
			}
			echo '<p class="links hover"><a href="' . h(ME) . 'event=">' . lang(246) . "</a>\n";
			echo "</div>\n";
		}
	} elseif (support("extension")) { // an extension belongs to the database, it only has its objects in a schema
		$extensions = get_rows("SELECT e.extname, e.extversion, n.nspname, obj_description(e.oid, 'pg_extension') AS comment
FROM pg_extension e
JOIN pg_namespace n ON n.oid = e.extnamespace
ORDER BY e.extname"); // not extnamespace::regnamespace which needs PostgreSQL 9.5
		if ($extensions) {
			echo "<div>\n";
			echo "<h3 id='extensions'>" . lang(94) . "</h3>\n";
			echo "<table class='odds'>\n";
			echo "<thead><tr><th>" . lang(219) . "<th>" . lang(323) . "<th>" . lang(16) . "<th>" . lang(66) . "<tbody>\n";
			foreach ($extensions as $row) {
				echo "<tr><th><code class='jush-pgsqlext'>" . h($row["extname"]) . "</code>"; // JUSH links the contrib modules to the documentation and the rest to PGXN
				echo "<td>" . h($row["extversion"]);
				echo "<td><a href='" . h(substr(ME, 0, -1) . url_escape($row["nspname"])) . "'>" . h($row["nspname"]) . "</a>"; // ME ends with ns=& on this page
				echo "<td>" . h($row["comment"]);
				echo "\n";
			}
			echo "</table>\n";
			echo "</div>\n";
		}
	}
}

}

// each page calls its own page_header(), if the footer should not be called then the page exits
page_footer();
