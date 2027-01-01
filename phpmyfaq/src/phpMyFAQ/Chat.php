<?php

/**
 * The Chat class provides methods for private user-to-user messaging.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2026-2027 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2026-01-19
 */

declare(strict_types=1);

namespace phpMyFAQ;

use DateMalformedStringException;
use DateTimeImmutable;
use Exception;
use phpMyFAQ\Entity\ChatMessage;

readonly class Chat
{
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    /**
     * Sends a new message from one user to another.
     *
     * @throws Exception
     */
    public function sendMessage(int $senderId, int $recipientId, string $message): ?ChatMessage
    {
        if (trim($message) === '') {
            return null;
        }

        $table = Database::getTablePrefix() . 'faqchat_messages';
        $nextId = $this->configuration->getDb()->nextId($table, 'id');

        $query = sprintf(
            "INSERT INTO %s (id, sender_id, recipient_id, message, is_read, created_at)
             VALUES (%d, %d, %d, '%s', 0, %s)",
            $table,
            $nextId,
            $senderId,
            $recipientId,
            $this->configuration->getDb()->escape($message),
            $this->configuration->getDb()->now(),
        );

        $result = $this->configuration->getDb()->query($query);

        if (!$result) {
            return null;
        }

        $chatMessage = new ChatMessage();
        $chatMessage
            ->setId($nextId)
            ->setSenderId($senderId)
            ->setRecipientId($recipientId)
            ->setMessage($message)
            ->setIsRead(false)
            ->setCreatedAt(new DateTimeImmutable());

        return $chatMessage;
    }

    /**
     * Retrieves the newest messages of the conversation between two users, oldest first.
     * The offset skips that many of the newest messages to page back in time.
     *
     * @return ChatMessage[]
     */
    public function getConversation(int $userId1, int $userId2, int $limit = 50, int $offset = 0): array
    {
        $query = sprintf(
            'SELECT id, sender_id, recipient_id, message, is_read, created_at
             FROM %sfaqchat_messages
             WHERE (sender_id = %d AND recipient_id = %d)
                OR (sender_id = %d AND recipient_id = %d)
             ORDER BY created_at DESC, id DESC',
            Database::getTablePrefix(),
            $userId1,
            $userId2,
            $userId2,
            $userId1,
        );

        // The drivers add their own paging clause; a raw LIMIT is invalid on SQL Server
        $result = $this->configuration->getDb()->query($query, $offset, $limit);
        $messages = [];

        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $messages[] = $this->mapRowToEntity($row);
        }

        return array_reverse($messages);
    }

    /**
     * Gets the list of all users with whom the given user has conversations.
     * Optimized to use correlated subqueries instead of N+1 queries.
     *
     * @return array<int, array{userId: int, displayName: string, lastMessage: string, lastMessageTime: string, unreadCount: int}>
     */
    public function getConversationList(int $userId): array
    {
        $prefix = Database::getTablePrefix();

        // Get all unique conversation partners first
        $partnersQuery = sprintf(
            'SELECT DISTINCT
                CASE WHEN sender_id = %d THEN recipient_id ELSE sender_id END as partner_id
             FROM %sfaqchat_messages
             WHERE sender_id = %d OR recipient_id = %d',
            $userId,
            $prefix,
            $userId,
            $userId,
        );

        $partnersResult = $this->configuration->getDb()->query($partnersQuery);
        if (!$partnersResult) {
            return [];
        }

        $partnerIds = [];
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($partnersResult);
            if (!$row instanceof \stdClass) {
                break;
            }

            $partnerIds[] = (int) $row->partner_id;
        }

        if ($partnerIds === []) {
            return [];
        }

        // Build a single query to get user info for all partners
        $partnerIdList = implode(',', $partnerIds);
        $userInfoQuery = sprintf(
            'SELECT user_id, display_name FROM %sfaquserdata WHERE user_id IN (%s)',
            $prefix,
            $partnerIdList,
        );
        $userInfoResult = $this->configuration->getDb()->query($userInfoQuery);
        $userInfo = [];
        while (true) {
            $row = $this->configuration->getDb()->fetchObject($userInfoResult);
            if (!$row instanceof \stdClass) {
                break;
            }

            $userInfo[(int) $row->user_id] = (string) ($row->display_name ?? 'Unknown User');
        }

        // Build conversations array with optimized queries per partner
        $conversations = [];
        foreach ($partnerIds as $partnerId) {
            // Get last message
            $lastMsgQuery = sprintf(
                'SELECT message, created_at FROM %sfaqchat_messages
                 WHERE (sender_id = %d AND recipient_id = %d)
                    OR (sender_id = %d AND recipient_id = %d)
                 ORDER BY created_at DESC',
                $prefix,
                $userId,
                $partnerId,
                $partnerId,
                $userId,
            );
            $lastMsgResult = $this->configuration->getDb()->query($lastMsgQuery, offset: 0, rowcount: 1);
            $lastMsg = $this->configuration->getDb()->fetchObject($lastMsgResult);

            // Get unread count
            $unreadQuery = sprintf(
                'SELECT COUNT(*) as cnt FROM %sfaqchat_messages
                 WHERE sender_id = %d AND recipient_id = %d AND is_read = 0',
                $prefix,
                $partnerId,
                $userId,
            );
            $unreadResult = $this->configuration->getDb()->query($unreadQuery);
            $unreadRow = $this->configuration->getDb()->fetchObject($unreadResult);

            $conversations[] = [
                'userId' => $partnerId,
                'displayName' => $userInfo[$partnerId] ?? 'Unknown User',
                'lastMessage' => $lastMsg instanceof \stdClass ? (string) ($lastMsg->message ?? '') : '',
                'lastMessageTime' => $lastMsg instanceof \stdClass ? (string) ($lastMsg->created_at ?? '') : '',
                'unreadCount' => $unreadRow instanceof \stdClass ? (int) ($unreadRow->cnt ?? 0) : 0,
            ];
        }

        // Sort by last message time descending
        usort($conversations, static fn($a, $b): int => strcmp($b['lastMessageTime'], $a['lastMessageTime']));

        return $conversations;
    }

    /**
     * Marks a specific message as read.
     */
    public function markAsRead(int $messageId, int $userId): bool
    {
        $query = sprintf(
            'UPDATE %sfaqchat_messages SET is_read = 1 WHERE id = %d AND recipient_id = %d',
            Database::getTablePrefix(),
            $messageId,
            $userId,
        );

        $result = $this->configuration->getDb()->query($query);

        return $result !== false && $result !== null;
    }

    /**
     * Marks all messages in a conversation as read.
     */
    public function markConversationAsRead(int $userId, int $partnerId): bool
    {
        $query = sprintf(
            'UPDATE %sfaqchat_messages SET is_read = 1 WHERE sender_id = %d AND recipient_id = %d AND is_read = 0',
            Database::getTablePrefix(),
            $partnerId,
            $userId,
        );

        $result = $this->configuration->getDb()->query($query);

        return $result !== false && $result !== null;
    }

    /**
     * Gets the total count of unread messages for a user.
     */
    public function getUnreadCount(int $userId): int
    {
        $query = sprintf(
            'SELECT COUNT(*) as count FROM %sfaqchat_messages WHERE recipient_id = %d AND is_read = 0',
            Database::getTablePrefix(),
            $userId,
        );

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);

        return $row instanceof \stdClass ? (int) ($row->count ?? 0) : 0;
    }

    /**
     * Gets new messages since a given message ID (for SSE polling).
     *
     * @return ChatMessage[]
     */
    public function getNewMessages(int $userId, int $lastMessageId): array
    {
        $query = sprintf('SELECT id, sender_id, recipient_id, message, is_read, created_at
             FROM %sfaqchat_messages
             WHERE recipient_id = %d AND id > %d
             ORDER BY created_at ASC', Database::getTablePrefix(), $userId, $lastMessageId);

        $result = $this->configuration->getDb()->query($query);
        $messages = [];

        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $messages[] = $this->mapRowToEntity($row);
        }

        return $messages;
    }

    /**
     * Searches for users by display name (for starting new conversations).
     *
     * @return array<int, array{userId: int, displayName: string}>
     */
    public function searchUsers(string $searchTerm, int $excludeUserId, int $limit = 10): array
    {
        $escapedTerm = $this->configuration->getDb()->escape(mb_strtolower($searchTerm));

        // Escape LIKE metacharacters (%, _) to prevent wildcard injection
        $escapedTerm = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $escapedTerm);

        $query = sprintf(
            "SELECT u.user_id, ud.display_name
             FROM %sfaquser u
             LEFT JOIN %sfaquserdata ud ON u.user_id = ud.user_id
             WHERE u.user_id != %d
               AND u.user_id > 0
               AND LOWER(ud.display_name) LIKE '%%%s%%' ESCAPE '|'
               AND u.account_status = 'active'
             ORDER BY ud.display_name ASC, u.user_id ASC",
            Database::getTablePrefix(),
            Database::getTablePrefix(),
            $excludeUserId,
            $escapedTerm,
        );

        // SQL Server pages with OFFSET ... FETCH, which needs the ORDER BY above
        $result = $this->configuration->getDb()->query($query, offset: 0, rowcount: $limit);
        $users = [];

        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $users[] = [
                'userId' => (int) $row->user_id,
                'displayName' => (string) ($row->display_name ?? 'Unknown'),
            ];
        }

        return $users;
    }

    /**
     * Converts a message to an array for JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function messageToArray(ChatMessage $message): array
    {
        $senderInfo = $this->getUserInfo($message->getSenderId());

        return [
            'id' => $message->getId(),
            'senderId' => $message->getSenderId(),
            'senderName' => $senderInfo['display_name'] ?? 'Unknown User',
            'recipientId' => $message->getRecipientId(),
            'message' => $message->getMessage(),
            'isRead' => $message->isRead(),
            'createdAt' => $message->getCreatedAt()->format('c'),
        ];
    }

    /**
     * Converts multiple messages to an array for JSON serialization.
     * Optimized to batch fetch user info for all senders in a single query.
     *
     * @param ChatMessage[] $messages
     * @return list<array<string, mixed>>
     */
    public function messagesToArray(array $messages): array
    {
        if ($messages === []) {
            return [];
        }

        // Collect unique sender IDs
        $senderIds = array_unique(array_map(static fn(ChatMessage $m): int => $m->getSenderId(), $messages));

        // Batch fetch user info
        $userInfo = $this->getBatchUserInfo($senderIds);

        return array_values(array_map(static fn(ChatMessage $message): array => [
            'id' => $message->getId(),
            'senderId' => $message->getSenderId(),
            'senderName' => $userInfo[$message->getSenderId()] ?? 'Unknown User',
            'recipientId' => $message->getRecipientId(),
            'message' => $message->getMessage(),
            'isRead' => $message->isRead(),
            'createdAt' => $message->getCreatedAt()->format('c'),
        ], $messages));
    }

    /**
     * Gets user info for multiple users in a single query.
     *
     * @param int[] $userIds
     * @return array<int, string> Map of userId => displayName
     */
    private function getBatchUserInfo(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $idList = implode(',', array_map(intval(...), $userIds));
        $query = sprintf(
            'SELECT user_id, display_name FROM %sfaquserdata WHERE user_id IN (%s)',
            Database::getTablePrefix(),
            $idList,
        );

        $result = $this->configuration->getDb()->query($query);
        $userInfo = [];

        while (true) {
            $row = $this->configuration->getDb()->fetchObject($result);
            if (!$row instanceof \stdClass) {
                break;
            }

            $userInfo[(int) $row->user_id] = (string) ($row->display_name ?? 'Unknown User');
        }

        return $userInfo;
    }

    /**
     * Gets user information by user ID.
     *
     * @return array{display_name: string|null, email: string|null}
     */
    private function getUserInfo(int $userId): array
    {
        $query = sprintf(
            'SELECT display_name, email FROM %sfaquserdata WHERE user_id = %d',
            Database::getTablePrefix(),
            $userId,
        );

        $result = $this->configuration->getDb()->query($query);
        $row = $this->configuration->getDb()->fetchObject($result);

        return [
            'display_name' => $row instanceof \stdClass ? (string) ($row->display_name ?? '') : null,
            'email' => $row instanceof \stdClass ? (string) ($row->email ?? '') : null,
        ];
    }

    /**
     * Maps a database row to a ChatMessage entity.
     * @throws DateMalformedStringException
     */
    private function mapRowToEntity(\stdClass $row): ChatMessage
    {
        $chatMessage = new ChatMessage();
        $chatMessage
            ->setId((int) $row->id)
            ->setSenderId((int) $row->sender_id)
            ->setRecipientId((int) $row->recipient_id)
            ->setMessage((string) $row->message)
            ->setIsRead((int) $row->is_read !== 0)
            ->setCreatedAt(new DateTimeImmutable((string) $row->created_at));

        return $chatMessage;
    }
}
