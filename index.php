<?php
// Bot configuration - Get from environment variables on Render
define('BOT_TOKEN', getenv('BOT_TOKEN') ?: 'Place_Your_Token_Here');
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('USERS_FILE', 'users.json');
define('ERROR_LOG', 'error.log');
define('WEBHOOK_URL', getenv('WEBHOOK_URL') ?: '');

// Initialize file permissions on first run
function initializeFiles() {
    if (!file_exists(USERS_FILE)) {
        file_put_contents(USERS_FILE, json_encode([]));
        chmod(USERS_FILE, 0664);
    }
    
    if (!file_exists(ERROR_LOG)) {
        file_put_contents(ERROR_LOG, '');
        chmod(ERROR_LOG, 0664);
    }
}

// Error logging
function logError($message) {
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents(ERROR_LOG, "[$timestamp] $message\n", FILE_APPEND);
}

// Set webhook
function setWebhook() {
    try {
        if (empty(WEBHOOK_URL)) {
            logError("WEBHOOK_URL is not set in environment variables");
            return false;
        }
        
        $url = API_URL . 'setWebhook?url=' . urlencode(WEBHOOK_URL);
        $result = file_get_contents($url);
        $response = json_decode($result, true);
        
        if ($response['ok']) {
            logError("Webhook set successfully: " . WEBHOOK_URL);
            return true;
        } else {
            logError("Webhook setup failed: " . $response['description']);
            return false;
        }
    } catch (Exception $e) {
        logError("setWebhook failed: " . $e->getMessage());
        return false;
    }
}

// Delete webhook (for debugging)
function deleteWebhook() {
    try {
        $url = API_URL . 'deleteWebhook';
        $result = file_get_contents($url);
        logError("Webhook deleted for debugging");
        return true;
    } catch (Exception $e) {
        logError("deleteWebhook failed: " . $e->getMessage());
        return false;
    }
}

// Data management
function loadUsers() {
    try {
        if (!file_exists(USERS_FILE)) {
            file_put_contents(USERS_FILE, json_encode([]));
        }
        $data = file_get_contents(USERS_FILE);
        return json_decode($data, true) ?: [];
    } catch (Exception $e) {
        logError("Load users failed: " . $e->getMessage());
        return [];
    }
}

function saveUsers($users) {
    try {
        $result = file_put_contents(USERS_FILE, json_encode($users, JSON_PRETTY_PRINT));
        if ($result === false) {
            logError("Failed to write to users.json");
            return false;
        }
        return true;
    } catch (Exception $e) {
        logError("Save users failed: " . $e->getMessage());
        return false;
    }
}

// Message sending with inline keyboard
function sendMessage($chat_id, $text, $keyboard = null) {
    try {
        $params = [
            'chat_id' => $chat_id,
            'text' => $text,
            'parse_mode' => 'HTML'
        ];
        
        if ($keyboard) {
            $params['reply_markup'] = json_encode([
                'inline_keyboard' => $keyboard
            ]);
        }
        
        $url = API_URL . 'sendMessage?' . http_build_query($params);
        $response = file_get_contents($url);
        return true;
    } catch (Exception $e) {
        logError("Send message failed for chat $chat_id: " . $e->getMessage());
        return false;
    }
}

// Main keyboard
function getMainKeyboard() {
    return [
        [['text' => '💰 Earn', 'callback_data' => 'earn'], ['text' => '💳 Balance', 'callback_data' => 'balance']],
        [['text' => '🏆 Leaderboard', 'callback_data' => 'leaderboard'], ['text' => '👥 Referrals', 'callback_data' => 'referrals']],
        [['text' => '🏧 Withdraw', 'callback_data' => 'withdraw'], ['text' => '❓ Help', 'callback_data' => 'help']]
    ];
}

// Process commands and callbacks
function processUpdate($update) {
    $users = loadUsers();
    
    if (isset($update['message'])) {
        $chat_id = $update['message']['chat']['id'];
        $text = trim($update['message']['text'] ?? '');
        
        // Create new user if doesn't exist
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => substr(md5($chat_id . time()), 0, 8),
                'referred_by' => null
            ];
        }
        
        if (strpos($text, '/start') === 0) {
            $parts = explode(' ', $text);
            $ref = $parts[1] ?? null;
            
            if ($ref && !$users[$chat_id]['referred_by']) {
                foreach ($users as $id => $user) {
                    if ($user['ref_code'] === $ref && $id != $chat_id) {
                        $users[$chat_id]['referred_by'] = $id;
                        $users[$id]['referrals']++;
                        $users[$id]['balance'] += 50; // Referral bonus
                        sendMessage($id, "🎉 New referral! +50 points bonus!");
                        break;
                    }
                }
            }
            
            $msg = "Welcome to Earning Bot!\nEarn points, invite friends, and withdraw your earnings!\nYour referral code: <b>{$users[$chat_id]['ref_code']}</b>";
            sendMessage($chat_id, $msg, getMainKeyboard());
        }
        
    } elseif (isset($update['callback_query'])) {
        $chat_id = $update['callback_query']['message']['chat']['id'];
        $data = $update['callback_query']['data'];
        
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => substr(md5($chat_id . time()), 0, 8),
                'referred_by' => null
            ];
        }
        
        switch ($data) {
            case 'earn':
                $time_diff = time() - $users[$chat_id]['last_earn'];
                if ($time_diff < 60) {
                    $remaining = 60 - $time_diff;
                    $msg = "⏳ Please wait $remaining seconds before earning again!";
                } else {
                    $earn = 10;
                    $users[$chat_id]['balance'] += $earn;
                    $users[$chat_id]['last_earn'] = time();
                    $msg = "✅ You earned $earn points!\nNew balance: {$users[$chat_id]['balance']}";
                }
                break;
                
            case 'balance':
                $msg = "💳 Your Balance\nPoints: {$users[$chat_id]['balance']}\nReferrals: {$users[$chat_id]['referrals']}";
                break;
                
            case 'leaderboard':
                $sorted = [];
                foreach ($users as $id => $user) {
                    $sorted[$id] = $user['balance'];
                }
                arsort($sorted);
                $top = array_slice($sorted, 0, 5, true);
                $msg = "🏆 Top Earners\n";
                $i = 1;
                foreach ($top as $id => $bal) {
                    $msg .= "$i. User $id: $bal points\n";
                    $i++;
                }
                break;
                
            case 'referrals':
                $msg = "👥 Referral System\nYour code: <b>{$users[$chat_id]['ref_code']}</b>\nReferrals: {$users[$chat_id]['referrals']}\nInvite link: https://t.me/" . explode(':', BOT_TOKEN)[0] . "?start={$users[$chat_id]['ref_code']}\n50 points per referral!";
                break;
                
            case 'withdraw':
                $min = 100;
                if ($users[$chat_id]['balance'] < $min) {
                    $msg = "🏧 Withdrawal\nMinimum: $min points\nYour balance: {$users[$chat_id]['balance']}\nNeed " . ($min - $users[$chat_id]['balance']) . " more points!";
                } else {
                    $amount = $users[$chat_id]['balance'];
                    $users[$chat_id]['balance'] = 0;
                    $msg = "🏧 Withdrawal of $amount points requested!\nOur team will process it soon.";
                }
                break;
                
            case 'help':
                $msg = "❓ Help\n💰 Earn: Get 10 points/min\n👥 Refer: 50 points/ref\n🏧 Withdraw: Min 100 points\nUse buttons below to navigate!";
                break;
        }
        
        sendMessage($chat_id, $msg, getMainKeyboard());
    }
    
    saveUsers($users);
}

// Handle incoming webhook
function handleWebhook() {
    try {
        $content = file_get_contents("php://input");
        $update = json_decode($content, true);
        
        if (!$update) {
            logError("Invalid JSON received");
            http_response_code(400);
            echo "Invalid JSON";
            return;
        }
        
        // Log incoming update (optional, for debugging)
        // logError("Received update: " . json_encode($update));
        
        // Process the update
        processUpdate($update);
        
        // Always return 200 OK to Telegram
        http_response_code(200);
        echo "OK";
        
    } catch (Exception $e) {
        logError("Webhook error: " . $e->getMessage());
        http_response_code(500);
        echo "Internal Server Error";
    }
}

// Main entry point
initializeFiles();

// Route based on request
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // This is a webhook call from Telegram
    handleWebhook();
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Manual webhook setup/debugging
    if (isset($_GET['action'])) {
        switch ($_GET['action']) {
            case 'setwebhook':
                if (setWebhook()) {
                    echo "Webhook set successfully!";
                } else {
                    echo "Failed to set webhook";
                }
                break;
            case 'deletewebhook':
                deleteWebhook();
                echo "Webhook deleted!";
                break;
            case 'info':
                $url = API_URL . 'getMe';
                $result = file_get_contents($url);
                echo "<pre>" . json_encode(json_decode($result, true), JSON_PRETTY_PRINT) . "</pre>";
                break;
            default:
                echo "Available actions: setwebhook, deletewebhook, info";
        }
    } else {
        echo "Telegram Bot is running!<br>";
        echo "Use ?action=setwebhook to set webhook<br>";
        echo "Use ?action=deletewebhook to remove webhook<br>";
        echo "Use ?action=info to get bot info";
    }
}
?>