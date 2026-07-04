<?php
// match.php - Complete matchmaking and signaling backend

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once 'db.php';

class Matchmaking {
    private $db;
    private $conn;
    
    public function __construct() {
        $this->db = Database::getInstance();
        $this->conn = $this->db->getConnection();
        
        // Clean up old records on each request
        $this->db->cleanupOldRecords();
    }
    
    public function handleRequest() {
        $input = json_decode(file_get_contents('php://input'), true);
        
        if (!$input || !isset($input['action'])) {
            echo json_encode(['error' => 'Invalid request']);
            return;
        }
        
        $action = $input['action'];
        
        switch ($action) {
            case 'register':
                $this->registerUser($input);
                break;
            case 'find':
                $this->findMatch($input);
                break;
            case 'release':
                $this->releaseUser($input);
                break;
            case 'signal':
                $this->handleSignal($input);
                break;
            case 'poll':
                $this->pollSignals($input);
                break;
            case 'status':
                $this->getStatus($input);
                break;
            default:
                echo json_encode(['error' => 'Unknown action']);
        }
    }
    
    // Register a new user session
    private function registerUser($input) {
        $userId = isset($input['userId']) ? $input['userId'] : null;
        
        if (!$userId) {
            // Generate new user ID
            $userId = $this->db->generateUniqueId();
            
            $stmt = $this->conn->prepare("
                INSERT INTO active_users (user_id, status) 
                VALUES (?, 'available')
            ");
            $stmt->bind_param("s", $userId);
            
            if ($stmt->execute()) {
                echo json_encode([
                    'success' => true,
                    'userId' => $userId,
                    'status' => 'available'
                ]);
            } else {
                echo json_encode(['error' => 'Failed to register user']);
            }
        } else {
            // Check if user exists, if not create new
            $stmt = $this->conn->prepare("
                SELECT user_id FROM active_users WHERE user_id = ?
            ");
            $stmt->bind_param("s", $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                $stmt = $this->conn->prepare("
                    INSERT INTO active_users (user_id, status) 
                    VALUES (?, 'available')
                ");
                $stmt->bind_param("s", $userId);
                $stmt->execute();
            }
            
            echo json_encode([
                'success' => true,
                'userId' => $userId,
                'status' => 'available'
            ]);
        }
    }
    
    // Find a match for the user
    private function findMatch($input) {
        $userId = isset($input['userId']) ? $input['userId'] : null;
        
        if (!$userId) {
            echo json_encode(['error' => 'User ID required']);
            return;
        }
        
        // Check if user is already in a call
        $stmt = $this->conn->prepare("
            SELECT status, partner_id FROM active_users WHERE user_id = ?
        ");
        $stmt->bind_param("s", $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        
        if (!$user) {
            echo json_encode(['error' => 'User not found']);
            return;
        }
        
        if ($user['status'] === 'in_call') {
            echo json_encode([
                'success' => true,
                'match' => true,
                'roomId' => $this->getUserRoom($userId),
                'partnerId' => $user['partner_id']
            ]);
            return;
        }
        
        // Find an available partner
        $stmt = $this->conn->prepare("
            SELECT user_id FROM active_users 
            WHERE status = 'available' 
            AND user_id != ? 
            ORDER BY RAND() 
            LIMIT 1
        ");
        $stmt->bind_param("s", $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $partner = $result->fetch_assoc();
        
        if ($partner) {
            // Create a room
            $roomId = $this->db->generateUniqueId();
            $partnerId = $partner['user_id'];
            
            // Update both users
            $this->conn->begin_transaction();
            
            try {
                // Update current user
                $stmt = $this->conn->prepare("
                    UPDATE active_users 
                    SET status = 'in_call', room_id = ?, partner_id = ? 
                    WHERE user_id = ?
                ");
                $stmt->bind_param("sss", $roomId, $partnerId, $userId);
                $stmt->execute();
                
                // Update partner
                $stmt = $this->conn->prepare("
                    UPDATE active_users 
                    SET status = 'in_call', room_id = ?, partner_id = ? 
                    WHERE user_id = ?
                ");
                $stmt->bind_param("sss", $roomId, $userId, $partnerId);
                $stmt->execute();
                
                $this->conn->commit();
                
                echo json_encode([
                    'success' => true,
                    'match' => true,
                    'roomId' => $roomId,
                    'partnerId' => $partnerId
                ]);
                
            } catch (Exception $e) {
                $this->conn->rollback();
                echo json_encode(['error' => 'Failed to create match']);
            }
        } else {
            // No partner available
            echo json_encode([
                'success' => true,
                'match' => false,
                'message' => 'No partners available'
            ]);
        }
    }
    
    // Release user from current match
    private function releaseUser($input) {
        $userId = isset($input['userId']) ? $input['userId'] : null;
        
        if (!$userId) {
            echo json_encode(['error' => 'User ID required']);
            return;
        }
        
        // Get current room and partner
        $stmt = $this->conn->prepare("
            SELECT room_id, partner_id FROM active_users WHERE user_id = ?
        ");
        $stmt->bind_param("s", $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        
        if (!$user) {
            echo json_encode(['error' => 'User not found']);
            return;
        }
        
        $roomId = $user['room_id'];
        $partnerId = $user['partner_id'];
        
        // Begin transaction
        $this->conn->begin_transaction();
        
        try {
            // Update current user
            $stmt = $this->conn->prepare("
                UPDATE active_users 
                SET status = 'available', room_id = NULL, partner_id = NULL 
                WHERE user_id = ?
            ");
            $stmt->bind_param("s", $userId);
            $stmt->execute();
            
            // Update partner if exists and in same room
            if ($partnerId) {
                $stmt = $this->conn->prepare("
                    UPDATE active_users 
                    SET status = 'available', room_id = NULL, partner_id = NULL 
                    WHERE user_id = ? AND room_id = ?
                ");
                $stmt->bind_param("ss", $partnerId, $roomId);
                $stmt->execute();
            }
            
            // Delete signaling messages for this room
            $stmt = $this->conn->prepare("
                DELETE FROM signaling_messages WHERE room_id = ?
            ");
            $stmt->bind_param("s", $roomId);
            $stmt->execute();
            
            $this->conn->commit();
            
            echo json_encode([
                'success' => true,
                'message' => 'User released'
            ]);
            
        } catch (Exception $e) {
            $this->conn->rollback();
            echo json_encode(['error' => 'Failed to release user']);
        }
    }
    
    // Handle signaling messages (WebRTC)
    private function handleSignal($input) {
        $userId = isset($input['userId']) ? $input['userId'] : null;
        $roomId = isset($input['roomId']) ? $input['roomId'] : null;
        $signal = isset($input['signal']) ? $input['signal'] : null;
        
        if (!$userId || !$roomId || !$signal) {
            echo json_encode(['error' => 'Missing required fields']);
            return;
        }
        
        // Get partner ID
        $stmt = $this->conn->prepare("
            SELECT partner_id FROM active_users WHERE user_id = ? AND room_id = ?
        ");
        $stmt->bind_param("ss", $userId, $roomId);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        
        if (!$user || !$user['partner_id']) {
            echo json_encode(['error' => 'Partner not found']);
            return;
        }
        
        $partnerId = $user['partner_id'];
        
        // Store signal message for partner
        $signalJson = json_encode($signal);
        $stmt = $this->conn->prepare("
            INSERT INTO signaling_messages (room_id, from_user, to_user, signal_data) 
            VALUES (?, ?, ?, ?)
        ");
        $stmt->bind_param("ssss", $roomId, $userId, $partnerId, $signalJson);
        
        if ($stmt->execute()) {
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['error' => 'Failed to store signal']);
        }
    }
    
    // Poll for new signaling messages
    private function pollSignals($input) {
        $userId = isset($input['userId']) ? $input['userId'] : null;
        $roomId = isset($input['roomId']) ? $input['roomId'] : null;
        
        if (!$userId || !$roomId) {
            echo json_encode(['error' => 'Missing required fields']);
            return;
        }
        
        // Get partner info
        $stmt = $this->conn->prepare("
            SELECT partner_id, status FROM active_users WHERE user_id = ? AND room_id = ?
        ");
        $stmt->bind_param("ss", $userId, $roomId);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        
        if (!$user) {
            echo json_encode(['error' => 'User not in room']);
            return;
        }
        
        // Check if partner is still in call
        $partnerId = $user['partner_id'];
        if ($partnerId) {
            $stmt = $this->conn->prepare("
                SELECT status FROM active_users WHERE user_id = ?
            ");
            $stmt->bind_param("s", $partnerId);
            $stmt->execute();
            $result = $stmt->get_result();
            $partner = $result->fetch_assoc();
            
            if (!$partner || $partner['status'] !== 'in_call') {
                echo json_encode([
                    'partnerLeft' => true,
                    'signals' => []
                ]);
                return;
            }
        }
        
        // Get undelivered signals for this user
        $stmt = $this->conn->prepare("
            SELECT signal_data FROM signaling_messages 
            WHERE room_id = ? AND to_user = ? AND delivered = FALSE
            ORDER BY created_at ASC
        ");
        $stmt->bind_param("ss", $roomId, $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $signals = [];
        $signalIds = [];
        
        while ($row = $result->fetch_assoc()) {
            $signal = json_decode($row['signal_data'], true);
            if ($signal) {
                $signals[] = $signal;
            }
        }
        
        // Mark signals as delivered
        if (!empty($signals)) {
            $stmt = $this->conn->prepare("
                UPDATE signaling_messages 
                SET delivered = TRUE 
                WHERE room_id = ? AND to_user = ? AND delivered = FALSE
            ");
            $stmt->bind_param("ss", $roomId, $userId);
            $stmt->execute();
        }
        
        echo json_encode([
            'success' => true,
            'signals' => $signals,
            'partnerLeft' => false
        ]);
    }
    
    // Get user status
    private function getStatus($input) {
        $userId = isset($input['userId']) ? $input['userId'] : null;
        
        if (!$userId) {
            echo json_encode(['error' => 'User ID required']);
            return;
        }
        
        $stmt = $this->conn->prepare("
            SELECT status, room_id, partner_id FROM active_users WHERE user_id = ?
        ");
        $stmt->bind_param("s", $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        
        if ($user) {
            echo json_encode([
                'success' => true,
                'status' => $user['status'],
                'roomId' => $user['room_id'],
                'partnerId' => $user['partner_id']
            ]);
        } else {
            echo json_encode(['error' => 'User not found']);
        }
    }
    
    // Helper: Get user's room
    private function getUserRoom($userId) {
        $stmt = $this->conn->prepare("
            SELECT room_id FROM active_users WHERE user_id = ?
        ");
        $stmt->bind_param("s", $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        return $row ? $row['room_id'] : null;
    }
}

// Process the request
$matchmaking = new Matchmaking();
$matchmaking->handleRequest();
?>
