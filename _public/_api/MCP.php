<?php

declare(strict_types=1);

namespace HoseaApi;

use vielhuber\simplemcp\Attributes\McpTool;
use vielhuber\simplemcp\Attributes\Schema;

class MCP
{
    use DateParserTrait;

    private \vielhuber\dbhelper\dbhelper $db;

    public function __construct()
    {
        // load root .env for DB credentials (simplemcp already loaded _mcp/.env)
        \Dotenv\Dotenv::createImmutable(__DIR__ . '/../../')->safeLoad();

        $this->db = new \vielhuber\dbhelper\dbhelper();
        $this->db->connect(
            'pdo',
            $_SERVER['DB_CONNECTION'],
            $_SERVER['DB_HOST'],
            $_SERVER['DB_USERNAME'],
            $_SERVER['DB_PASSWORD'],
            $_SERVER['DB_DATABASE'],
            $_SERVER['DB_PORT']
        );
    }

    // --- MCP Tools ---

    /**
     * Create a new appointment.
     *
     * @return string
     */
    #[
        McpTool(
            description: 'Create a new appointment. Date must be YYYY-MM-DD. Optional timeFrom/timeTo in HH:MM format.'
        )
    ]
    public function createAppointment(
        #[Schema(type: 'string', description: 'Title of the appointment.')] string $project,
        #[Schema(type: 'string', description: 'Date in ISO format YYYY-MM-DD.')] string $date,
        #[Schema(type: 'string', description: 'Description or notes.')] string $description,
        #[Schema(type: 'string', description: 'Optional start time HH:MM.')] string $timeFrom = '',
        #[Schema(type: 'string', description: 'Optional end time HH:MM.')] string $timeTo = '',
        #[
            Schema(type: 'string', description: 'Status: fixed (default), allday, todo, scheduled.')
        ]
        string $status = 'fixed',
        #[Schema(type: 'string', description: 'Priority: A-Z or empty.')] string $priority = '',
        #[
            Schema(type: 'string', description: 'Optional duration in hours (can differ from timeFrom/timeTo).')
        ]
        string $time = ''
    ): string {
        $dateFormatted = $this->isoToAppDate($date, $timeFrom, $timeTo);
        $id = $this->db->insert('tickets', [
            'user_id' => $this->firstUserId(),
            'status' => $status,
            'priority' => $priority,
            'date' => $dateFormatted,
            'time' => $time,
            'project' => $project,
            'description' => $description,
            'updated_at' => date('Y-m-d H:i:s')
        ]);
        return json_encode(['success' => true, 'id' => $id]);
    }

    /**
     * Read appointments, optionally filtered by date range or search term.
     * The response includes a `count` field with the exact number of appointments — use this authoritative value instead of manually counting the data array.
     *
     * @return string
     */
    #[McpTool(description: 'Read appointments. Filter by dateFrom/dateTo (YYYY-MM-DD) or search term. Without any filters defaults to a window from 7 days ago to 30 days ahead so the response stays under a few KB instead of dumping ~30k historical tickets. Response contains a count field and a total field (matches before limit).')]
    public function readAppointments(
        #[Schema(type: 'string', description: 'Optional start date filter YYYY-MM-DD.')] string $dateFrom = '',
        #[Schema(type: 'string', description: 'Optional end date filter YYYY-MM-DD.')] string $dateTo = '',
        #[Schema(type: 'string', description: 'Optional search string for project or description.')] string $search = '',
        #[Schema(type: 'integer', description: 'Max number of entries to return (default 200). Hard cap to keep responses small. Combine with dateFrom/dateTo for older data.')] int $limit = 200
    ): string {
        // sensible default window when caller passes no filters at all — DB has
        // ~30k historical tickets and an unfiltered dump is ~27 MB which times
        // out downstream (fastmcp → aihelper → tokenization)
        if ($dateFrom === '' && $dateTo === '' && $search === '') {
            $dateFrom = date('Y-m-d', strtotime('-7 days'));
            $dateTo = date('Y-m-d', strtotime('+30 days'));
        }
        if ($limit < 1) {
            $limit = 1;
        }
        if ($limit > 2000) {
            $limit = 2000;
        }

        $tickets = $this->db->fetch_all(
            'SELECT id, status, priority, date, time, project, description, updated_at
             FROM tickets
             WHERE user_id = ?
             ORDER BY id DESC',
            $this->firstUserId()
        );

        $result = [];
        foreach ($tickets as $ticket) {
            if ($search !== '' && stripos($ticket['project'] . ' ' . $ticket['description'], $search) === false) {
                continue;
            }
            $parsedDates = $this->parseDateString($ticket['date'] ?? '');
            $matchesDates = false;
            $expandedDates = [];
            foreach ($parsedDates as $parsed) {
                $d = $parsed['date'] ?? '';
                if ($d === '') {
                    $matchesDates = true;
                    continue;
                }
                if ($dateFrom !== '' && $d < $dateFrom) {
                    continue;
                }
                if ($dateTo !== '' && $d > $dateTo) {
                    continue;
                }
                $matchesDates = true;
                $expandedDates[] = $parsed;
            }
            if (!$matchesDates && ($dateFrom !== '' || $dateTo !== '')) {
                continue;
            }
            $result[] = [
                'id' => $ticket['id'],
                'status' => $ticket['status'],
                'priority' => $ticket['priority'],
                'project' => $ticket['project'],
                'description' => $ticket['description'],
                'time' => $ticket['time'],
                'date_raw' => $ticket['date'],
                'dates' => $expandedDates ?: $parsedDates,
                'updated_at' => $ticket['updated_at']
            ];
        }

        $total = count($result);
        if ($total > $limit) {
            $result = array_slice($result, 0, $limit);
        }
        return json_encode([
            'success' => true,
            'count' => count($result),
            'total' => $total,
            'window' => ['dateFrom' => $dateFrom, 'dateTo' => $dateTo, 'search' => $search, 'limit' => $limit],
            'data' => $result
        ]);
    }

    /**
     * Update an existing appointment by ID.
     *
     * @return string
     */
    #[McpTool(description: 'Update an existing appointment by ID. Only provided fields are updated.')]
    public function updateAppointment(
        #[Schema(type: 'integer', description: 'ID of the appointment to update.')] int $id,
        #[Schema(type: 'string', description: 'New title.')] string $project = '',
        #[Schema(type: 'string', description: 'New date YYYY-MM-DD.')] string $date = '',
        #[Schema(type: 'string', description: 'New start time HH:MM.')] string $timeFrom = '',
        #[Schema(type: 'string', description: 'New end time HH:MM.')] string $timeTo = '',
        #[Schema(type: 'string', description: 'New description.')] string $description = '',
        #[Schema(type: 'string', description: 'New status: fixed, allday, todo, scheduled.')] string $status = '',
        #[Schema(type: 'string', description: 'New priority: A-Z or empty.')] string $priority = '',
        #[
            Schema(type: 'string', description: 'New duration in hours (can differ from timeFrom/timeTo).')
        ]
        string $time = ''
    ): string {
        $userId = $this->firstUserId();
        $ticket = $this->db->fetch_row('SELECT date FROM tickets WHERE id = ? AND user_id = ?', $id, $userId);
        if ($ticket === false) {
            return json_encode(['success' => false, 'message' => 'Not found.']);
        }
        $values = ['updated_at' => date('Y-m-d H:i:s')];
        if ($project !== '') {
            $values['project'] = $project;
        }
        if ($description !== '') {
            $values['description'] = $description;
        }
        if ($status !== '') {
            $values['status'] = $status;
        }
        if ($priority !== '') {
            $values['priority'] = $priority;
        }
        if ($time !== '') {
            $values['time'] = $time;
        }
        if ($date !== '') {
            // preserve existing time portion if no new time is provided
            if ($timeFrom === '' && $timeTo === '') {
                [$timeFrom, $timeTo] = $this->extractTimeFromDate($ticket['date'] ?? '');
                $timeFrom = $timeFrom ?? '';
                $timeTo = $timeTo ?? '';
            }
            $values['date'] = $this->isoToAppDate($date, $timeFrom, $timeTo);
        }
        $this->db->update('tickets', $values, ['id' => $id, 'user_id' => $userId]);
        return json_encode(['success' => true, 'id' => $id]);
    }

    /**
     * Delete an appointment by ID.
     *
     * @return string
     */
    #[McpTool(description: 'Delete an appointment by ID.')]
    public function deleteAppointment(
        #[Schema(type: 'integer', description: 'ID of the appointment to delete.')] int $id
    ): string {
        $userId = $this->firstUserId();
        $this->db->begin_transaction();
        try {
            if ($this->db->delete('tickets', ['id' => $id, 'user_id' => $userId]) !== 1) {
                $this->db->rollback();
                return json_encode(['success' => false, 'message' => 'Not found.']);
            }
            $this->db->delete('attachments', ['ticket_id' => $id]);
            $this->db->commit();
        } catch (\PDOException $exception) {
            if ($this->db->in_transaction()) {
                $this->db->rollback();
            }
            throw $exception;
        }
        return json_encode(['success' => true]);
    }

    // --- Helpers ---

    /**
     * Resolve the account on each call, including in long-lived MCP sessions.
     */
    private function firstUserId(): int
    {
        $userId = $this->db->fetch_var('SELECT id FROM users ORDER BY id ASC LIMIT 1');
        if ($userId === null) {
            throw new \RuntimeException('No user found.');
        }
        return (int) $userId;
    }

    /**
     * Convert ISO date (YYYY-MM-DD) to the app's storage format (DD.MM.YY [HH:MM-HH:MM]).
     */
    private function isoToAppDate(string $iso, string $timeFrom = '', string $timeTo = ''): string
    {
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $iso);
        if ($dt === false) {
            return $iso;
        }
        $formatted = $dt->format('d.m.y');
        if ($timeFrom !== '' && $timeTo !== '') {
            $formatted .= ' ' . $timeFrom . '-' . $timeTo;
        }
        return $formatted;
    }
}
