<?php
// db.php - Database connection configuration

class Database {
    private static $instance = null;
    private $connection;
    
    // Database credentials
    private $host = 'localhost';
    private $username = 'root';
    private $password = '';
    private $database = 'vidmeet';
    
    private function __construct() {
        try {
            $this->connection = new mysqli(
                $this->host,
                $this->username,
                $this->password,
                $this->database
            );
            
            if ($this->connection->connect_error) {
                throw new Exception("Connection failed: " . $this->connection->connect_error);
            }
            
            // Set charset to UTF-8
            $this->connection->set_charset("utf8mb4");
            
        } catch (Exception $e) {
            die(json_encode(['error' => 'Database connection failed: ' . $e->getMessage()]));
        }
    }
    
    // Singleton pattern
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function getConnection() {
        return $this->connection;
    }
    
    // Helper function to generate unique IDs
    public function generateUniqueId() {
        return uniqid() . '_' . bin2hex(random_bytes(8));
    }
    
    // Clean up old records (run periodically)
    public function cleanupOldRecords() {
        $stmt = $this->connection->prepare("
            DELETE FROM active_users 
            WHERE last_activity < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
            AND status != 'in_call'
        ");
        $stmt->execute();
        
        // Clean old signaling messages
        $stmt = $this->connection->prepare("
            DELETE FROM signaling_messages 
            WHERE created_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        ");
        $stmt->execute();
    }
}
?>
