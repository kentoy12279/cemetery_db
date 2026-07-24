<?php
/**
 * Database Configuration
 * Cemetery Records and Payment Management System
 */

// Database credentials
define('DB_HOST', 'localhost');
// Use a dedicated MySQL user with only SELECT/INSERT/UPDATE/DELETE on cemetery_db.
// CREATE this user once in MySQL:
//   CREATE USER 'cemetery_app'@'localhost' IDENTIFIED BY 'CHANGE_THIS_STRONG_PASSWORD';
//   GRANT SELECT, INSERT, UPDATE, DELETE ON cemetery_db.* TO 'cemetery_app'@'localhost';
//   FLUSH PRIVILEGES;
define('DB_USER', 'root');
define('DB_PASS', ''); // ← replace before deploying
define('DB_NAME', 'cemetery_db');

// Timezone
date_default_timezone_set('Asia/Manila');

// Start session with proper configuration
if (session_status() === PHP_SESSION_NONE) {
    // Prevent session fixation attacks
    ini_set('session.use_strict_mode', 1);
    ini_set('session.use_only_cookies', 1);
    ini_set('session.cookie_httponly', 1);
    ini_set('session.cookie_secure', 1); // HTTPS only — requires SSL/TLS on the server
    ini_set('session.cookie_samesite', 'Lax');
    
    session_start();
}


/**
 * Database Connection Class
 */
class Database {
    private $host = DB_HOST;
    private $user = DB_USER;
    private $pass = DB_PASS;
    private $dbname = DB_NAME;
    
    private $dbh;
    private $error;
    private $stmt;
    private $executed = false;  // Track if query was executed
    
    public function __construct() {
        // Set DSN
        $dsn = 'mysql:host=' . $this->host . ';dbname=' . $this->dbname . ';charset=utf8mb4';
        
        // Set options
        $options = array(
            PDO::ATTR_PERSISTENT => true,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        );
        
        try {
            $this->dbh = new PDO($dsn, $this->user, $this->pass, $options);
        } catch (PDOException $e) {
            $this->error = $e->getMessage();
            error_log('Database Connection Error: ' . $this->error);
            die('Database connection failed. Please contact administrator.');
        }
    }
    
    /**
     * Prepare statement
     */
    public function query($sql) {
        $this->stmt = $this->dbh->prepare($sql);
        $this->executed = false;  // Reset executed flag
    }
    
    /**
     * Bind values
     */
    public function bind($param, $value, $type = null) {
        if (is_null($type)) {
            switch (true) {
                case is_int($value):
                    $type = PDO::PARAM_INT;
                    break;
                case is_bool($value):
                    $type = PDO::PARAM_BOOL;
                    break;
                case is_null($value):
                    $type = PDO::PARAM_NULL;
                    break;
                default:
                    $type = PDO::PARAM_STR;
            }
        }
        $this->stmt->bindValue($param, $value, $type);
    }
    
    /**
     * Execute statement
     */
public function execute($debug = false) {
        if (!($this->stmt instanceof PDOStatement)) {
            error_log('ERROR: No statement prepared before execute()');
            return false;
        }
        
        $result = $this->stmt->execute();
        $this->executed = true;
        
        if (!$result) {
            // Always log on failure for debugging
            error_log('PDO Execute ERROR - SQL: ' . $this->stmt->queryString);
            error_log('PDO Error: ' . print_r($this->stmt->errorInfo(), true));
            error_log('Stmt Params Debug: ' . print_r($this->debugDumpParams(), true));
            if ($debug) {
                error_log('Full stmt debug dump:');
                ob_start();
                $this->stmt->debugDumpParams();
                error_log(ob_get_clean());
            }
        } elseif ($debug) {
            // Optional detailed logging when debug=true
            error_log('PDO Execute SUCCESS - SQL: ' . $this->stmt->queryString);
        }
        
        return $result;
    }
    
    /**
     * Get last error message
     */
    public function getError() {
        if ($this->stmt instanceof PDOStatement) {
            return $this->stmt->errorInfo();
        }
        return ["00000", null, "No statement prepared"];

    }
    
    
    /**
     * Get last error message as string
     */
    public function getLastError() {
        if ($this->stmt instanceof PDOStatement) {
            $error = $this->stmt->errorInfo();
            return $error[2] ?? 'Unknown error';
        }
        return 'No statement prepared or query not executed';
    }
    
    /**
     * Get result set as array
     * FIXED: Don't execute again if already executed
     */
    public function resultSet() {
        if (!$this->executed) {
            $this->execute();
        }
        return $this->stmt->fetchAll();
    }

    
    
    /**
     * Get single row
     * FIXED: Don't execute again if already executed
     */
    public function single() {
        if (!$this->executed) {
            $this->execute();
        }
        return $this->stmt->fetch();
    }
    
    /**
     * Get row count
     */
    public function rowCount() {
        return $this->stmt->rowCount();
    }
    
    /**
     * Get last inserted ID
     */
    public function lastInsertId() {
        return $this->dbh->lastInsertId();
    }
    
    /**
     * Begin transaction
     */
    public function beginTransaction() {
        return $this->dbh->beginTransaction();
    }
    
    /**
     * Commit transaction
     */
    public function commit() {
        return $this->dbh->commit();
    }
    
    /**
     * Rollback transaction
     */
    public function rollback() {
        if ($this->dbh->inTransaction()) {
            return $this->dbh->rollBack();
        }
        return true;
    }
    
    /**
     * Debug dump params
     */
    public function debugDumpParams() {
        if ($this->stmt instanceof PDOStatement) {
            return $this->stmt->debugDumpParams();
        }
        return 'No statement prepared';
    }
    
    /**
     * Get PDO connection for raw queries
     */
    public function getConnection() {
        return $this->dbh;
    }
}


// Initialize database connection
$db = new Database();

?>