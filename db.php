<?php
// =============================================
// db.php - Complete Database Connection & Setup
// Auto-creates database and tables on first run
// =============================================

class Database {
    private static $instance = null;
    private $connection;
    
    // ========== INFINITYFREE CREDENTIALS ==========
    private $host = 'sql123.infinityfree.com';
    private $username = 'if0_42335847';
    private $password = 'mCeLnrC1emBV';
    private $database = 'if0_42335847_db_vidmeet';
    // =============================================
    
    private function __construct() {
        try {
            // First connect without database to create it if needed
            $this->connection = new mysqli($this->host, $this->username, $this->password);
            
            if ($this->connection->connect_error) {
                throw new Exception("Connection failed: " . $this->connection->connect_error);
            }
            
            // Create database if it doesn't exist
            $this->createDatabaseIfNotExists();
            
            // Now select the database
            $this->connection->select_db($this->database);
            
            // Set charset
            $this->connection->set_charset("utf8mb4");
            
            // Create tables if they don't exist
            $this->createTablesIfNotExists();
            
        } catch (Exception $e) {
            die(json_encode([
                'error' => 'Database connection failed',
                'message' => $e->getMessage()
            ]));
        }
    }
    
    // Singleton pattern
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    // Get database connection
    public function getConnection() {
        return $this->connection;
    }
    
    // Create database if not exists
    private function createDatabaseIfNotExists() {
        $sql = "CREATE DATABASE IF NOT EXISTS `{$this->database}` 
                CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci";
        
        if (!$this->connection->query($sql)) {
            throw new Exception("Failed to create database: " . $this->connection->error);
        }
    }
    
    // Create all tables if they don't exist
    private function createTablesIfNotExists() {
        // Table 1: active_users
        $sql1 = "CREATE TABLE IF NOT EXISTS active_users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(36) NOT NULL UNIQUE,
            room_id VARCHAR(36) NULL,
            partner_id VARCHAR(36) NULL,
            status ENUM('available', 'matching', 'in_call', 'disconnected') DEFAULT 'available',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            last_activity TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_status (status),
            INDEX idx_user_id (user_id),
            INDEX idx_room_id (room_id),
            INDEX idx_partner_id (partner_id),
            INDEX idx_status_lastactivity (status, last_activity)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        
        // Table 2: signaling_messages
        $sql2 = "CREATE TABLE IF NOT EXISTS signaling_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            room_id VARCHAR(36) NOT NULL,
            from_user VARCHAR(36) NOT NULL,
            to_user VARCHAR(36) NOT NULL,
            signal_data JSON NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            delivered BOOLEAN DEFAULT FALSE,
            INDEX idx_room (room_id),
            INDEX idx_to_user (to_user),
            INDEX idx_from_user (from_user),
            INDEX idx_delivered (delivered),
            INDEX idx_created (created_at),
            INDEX idx_room_delivered (room_id, delivered)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        
        // Table 3: chat_messages
        $sql3 = "CREATE TABLE IF NOT EXISTS chat_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            room_id VARCHAR(36) NOT NULL,
            from_user VARCHAR(36) NOT NULL,
            to_user VARCHAR(36) NOT NULL,
            message TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_chat_room (room_id),
            INDEX idx_chat_from (from_user),
            INDEX idx_chat_to (to_user),
            INDEX idx_chat_created (created_at),
            INDEX idx_chat_room_created (room_id, created_at DESC)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        
        // Table 4: user_stats (optional)
        $sql4 = "CREATE TABLE IF NOT EXISTS user_stats (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(36) NOT NULL UNIQUE,
            total_sessions INT DEFAULT 0,
            total_duration INT DEFAULT 0,
            last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_stats_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        
        // Table 5: banned_users (optional)
        $sql5 = "CREATE TABLE IF NOT EXISTS banned_users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(36) NOT NULL UNIQUE,
            reason TEXT,
            banned_by VARCHAR(36),
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            expires_at TIMESTAMP NULL,
            INDEX idx_banned_user (user_id),
            INDEX idx_banned_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        
        // Table 6: reports (optional)
        $sql6 = "CREATE TABLE IF NOT EXISTS reports (
            id INT AUTO_INCREMENT PRIMARY KEY,
            reported_user VARCHAR(36) NOT NULL,
            reported_by VARCHAR(36) NOT NULL,
            room_id VARCHAR(36),
            reason TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            status ENUM('pending', 'reviewed', 'dismissed') DEFAULT 'pending',
            INDEX idx_reported (reported_user),
            INDEX idx_reported_by (reported_by),
            INDEX idx_report_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        
        // Execute all table creation queries
        $queries = [$sql1, $sql2, $sql3, $sql4, $sql5, $sql6];
        
        foreach ($queries as $sql) {
            if (!$this->connection->query($sql)) {
                throw new Exception("Failed to create table: " . $this->connection->error);
            }
        }
        
        // Insert sample data if tables are empty
        $this->insertSampleData();
    }
    
    // Insert sample data for testing
    private function insertSampleData() {
        // Check if we have any users
        $result = $this->connection->query("SELECT COUNT(*) as count FROM active_users");
        $row = $result->fetch_assoc();
        
        if ($row['count'] == 0) {
            // Insert sample users
            $this->connection->query("
                INSERT INTO active_users (user_id, status) VALUES 
                ('demo_user_1', 'available'),
                ('demo_user_2', 'available'),
                ('demo_user_3', 'available')
            ");
        }
    }
    
    // Generate unique ID
    public function generateUniqueId() {
        return uniqid() . '_' . bin2hex(random_bytes(8));
    }
    
    // Clean up old records
    public function cleanupOldRecords() {
        // Remove users inactive for more than 5 minutes (not in call)
        $stmt = $this->connection->prepare("
            DELETE FROM active_users 
            WHERE last_activity < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
            AND status != 'in_call'
        ");
        $stmt->execute();
        
        // Clean old signaling messages (older than 10 minutes)
        $stmt = $this->connection->prepare("
            DELETE FROM signaling_messages 
            WHERE created_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        ");
        $stmt->execute();
        
        // Reset stuck 'in_call' users
        $stmt = $this->connection->prepare("
            UPDATE active_users u1
            SET u1.status = 'available', 
                u1.room_id = NULL, 
                u1.partner_id = NULL
            WHERE u1.status = 'in_call' 
            AND NOT EXISTS (
                SELECT 1 FROM active_users u2 
                WHERE u2.partner_id = u1.user_id 
                AND u2.status = 'in_call'
            )
        ");
        $stmt->execute();
    }
    
    // Test connection
    public function testConnection() {
        try {
            $result = $this->connection->query("SELECT 1");
            return $result !== false;
        } catch (Exception $e) {
            return false;
        }
    }
    
    // Get database info
    public function getDatabaseInfo() {
        return [
            'host' => $this->host,
            'database' => $this->database,
            'connected' => $this->testConnection(),
            'tables' => $this->getTables()
        ];
    }
    
    // Get list of tables
    public function getTables() {
        $tables = [];
        $result = $this->connection->query("SHOW TABLES");
        while ($row = $result->fetch_array()) {
            $tables[] = $row[0];
        }
        return $tables;
    }
}

// =============================================
// AUTO-RUN SETUP when this file is accessed directly
// =============================================

// If this file is accessed directly (not included), run setup
if (basename($_SERVER['PHP_SELF']) == 'db.php') {
    try {
        $db = Database::getInstance();
        $info = $db->getDatabaseInfo();
        
        echo "<!DOCTYPE html>
        <html>
        <head>
            <title>Database Setup - VidMeet</title>
            <style>
                body { font-family: Arial, sans-serif; background: #0b0e14; color: #f0f4fc; padding: 40px; display: flex; justify-content: center; align-items: center; min-height: 100vh; margin: 0; }
                .container { background: #131a22; padding: 40px; border-radius: 20px; max-width: 600px; width: 100%; border: 1px solid #2b3848; }
                h1 { color: #5b8cff; margin-top: 0; }
                .success { color: #41d07e; }
                .error { color: #e04f5f; }
                .info { color: #f5b85b; }
                table { width: 100%; border-collapse: collapse; margin: 20px 0; }
                td { padding: 8px 12px; border-bottom: 1px solid #2b3848; }
                .status-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 8px; }
                .dot-green { background: #41d07e; }
                .dot-red { background: #e04f5f; }
                .footer { margin-top: 20px; font-size: 0.9rem; color: #6f839c; }
            </style>
        </head>
        <body>
            <div class='container'>
                <h1>🚀 VidMeet Database</h1>";
        
        if ($info['connected']) {
            echo "<p class='success'>✅ Database connected successfully!</p>";
            echo "<p><strong>Database:</strong> " . $info['database'] . "</p>";
            echo "<h3>📊 Tables Created:</h3>";
            echo "<table>";
            foreach ($info['tables'] as $table) {
                echo "<tr><td>✅</td><td>" . $table . "</td></tr>";
            }
            echo "</table>";
            
            // Show user count
            $conn = $db->getConnection();
            $result = $conn->query("SELECT COUNT(*) as count FROM active_users");
            $row = $result->fetch_assoc();
            echo "<p><strong>👥 Sample Users:</strong> " . $row['count'] . "</p>";
            
            echo "<p class='info'>💡 Your database is ready to use!</p>";
        } else {
            echo "<p class='error'>❌ Database connection failed!</p>";
            echo "<p>Please check your credentials in db.php</p>";
        }
        
        echo "<div class='footer'>VidMeet - Random Video Chat</div>
            </div>
        </body>
        </html>";
        
    } catch (Exception $e) {
        echo "<h2>❌ Error</h2>";
        echo "<p>" . $e->getMessage() . "</p>";
    }
}
?>
