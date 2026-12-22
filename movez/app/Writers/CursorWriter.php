<?php
declare(strict_types=1);

namespace App\Writers;

use App\Contracts\WriterInterface;
use App\DTOs\SessionDTO;
use App\DTOs\TurnDTO;
use App\Support\Json;
use App\Support\PlatformPaths;
use App\Support\SafePath;
use Illuminate\Support\Collection;
use PDO;

class CursorWriter extends AbstractWriter implements WriterInterface
{
    public function toolName(): string
    {
        return 'cursor';
    }

    /** @param Collection<int, SessionDTO> $sessions */
    public function write(Collection $sessions, string $projectPath): void
    {
        $storagePath = $this->getStoragePath();

        foreach ($sessions as $session) {
            $sessionId = SafePath::id($session->id);

            $encoded    = $this->encodeProjectPath($projectPath);
            $sessionDir = $storagePath . DIRECTORY_SEPARATOR . $encoded
                . DIRECTORY_SEPARATOR . 'agent-transcripts'
                . DIRECTORY_SEPARATOR . $sessionId;

            if (!is_dir($sessionDir)) {
                mkdir($sessionDir, 0755, true);
            }

            // ── Layer 1: JSONL transcript file ────────────────────────────────
            $lines = [];
            foreach ($session->turns as $turn) {
                if ($turn->role === 'user') {
                    $userText = str_contains($turn->content, '<user_query>')
                        ? $turn->content
                        : "<user_query>\n{$turn->content}\n</user_query>";
                    $lines[] = json_encode([
                        'role'    => 'user',
                        'message' => [
                            'content' => [[
                                'type' => 'text',
                                'text' => $userText,
                            ]],
                        ],
                    ], JSON_UNESCAPED_UNICODE);
                } else {
                    $lines[] = json_encode([
                        'role'    => 'assistant',
                        'message' => [
                            'content' => [[
                                'type' => 'text',
                                'text' => $turn->content,
                            ]],
                        ],
                    ], JSON_UNESCAPED_UNICODE);
                }
            }

            $filePath = $sessionDir . DIRECTORY_SEPARATOR . $sessionId . '.jsonl';
            file_put_contents($filePath, implode("\n", $lines) . "\n");

            // ── Layer 2: cursorDiskKV in global state.vscdb ───────────────────
            $this->writeToGlobalDb($session);
        }

        // ── Layer 3: workspace DB registration ────────────────────────────
        $this->writeToWorkspaceDbs([$projectPath => $sessions->all()]);
    }

    /**
     * Write composerData and bubbleId entries to Cursor's global state.vscdb
     * so the session appears and is openable in the Cursor sidebar.
     */
    protected function writeToGlobalDb(SessionDTO $session): void
    {
        $dbPath = $this->getGlobalDbPath();
        if (!$dbPath || !file_exists($dbPath)) {
            return; // Global DB not found — skip silently (JSONL still written)
        }

        $db = $this->openDb($dbPath);

        $createdAt   = $session->createdAt->getTimestampMs();
        $lastUpdated = $session->lastActiveAt->getTimestampMs();
        $tsMs        = $createdAt;

        $headers = [];
        $bubbles = [];

        foreach ($session->turns as $turn) {
            $bubbleId = $this->uuid4();
            $type     = $turn->role === 'user' ? 1 : 2;
            $text     = $turn->role === 'user'
                ? $this->stripUserQuery($turn->content)
                : $turn->content;

            $headers[] = ['bubbleId' => $bubbleId, 'type' => $type];
            $bubbles[$bubbleId] = $this->makeBubble($bubbleId, $type, $text, $tsMs);
            $tsMs += 1000;
        }

        $composerData = $this->makeComposerData($session->id, $session->title, $headers, $createdAt, $lastUpdated);

        // All or nothing: a crash or a lock must not leave half a conversation
        $this->inTransaction($db, function () use ($db, $session, $composerData, $bubbles): void {
            // Remove this session's earlier import. A key range, not LIKE: "_" in an id is a LIKE wildcard
            $db->prepare('DELETE FROM cursorDiskKV WHERE key = ?')->execute(["composerData:{$session->id}"]);
            $db->prepare('DELETE FROM cursorDiskKV WHERE key >= ? AND key < ?')
                ->execute(["bubbleId:{$session->id}:", "bubbleId:{$session->id};"]);

            $stmt = $db->prepare('INSERT INTO cursorDiskKV (key, value) VALUES (?, ?)');
            $stmt->execute(["composerData:{$session->id}", Json::encode($composerData)]);

            foreach ($bubbles as $bubbleId => $bubble) {
                $stmt->execute(["bubbleId:{$session->id}:{$bubbleId}", Json::encode($bubble)]);
            }
        });
    }

    private function openDb(string $path): PDO
    {
        $db = new PDO('sqlite:' . $path);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_TIMEOUT, 10);   // seconds to wait while Cursor holds the lock

        return $db;
    }

    private function inTransaction(PDO $db, \Closure $work): void
    {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $work();
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function makeComposerData(
        string $composerId,
        string $name,
        array  $headers,
        int    $createdAt,
        int    $lastUpdated,
    ): array {
        $lastHeader = end($headers) ?: null;

        return [
            '_v'                                    => 14,
            'composerId'                            => $composerId,
            'name'                                  => $name,
            'richText'                              => null,
            'hasLoaded'                             => true,
            'text'                                  => '',
            'fullConversationHeadersOnly'           => $headers,
            'conversationMap'                       => (object)[],
            'status'                                => 'completed',
            'generatingBubbleIds'                   => [],
            'isReadingLongFile'                     => null,
            'codeBlockData'                         => (object)[],
            'originalFileStates'                    => null,
            'newlyCreatedFiles'                     => null,
            'newlyCreatedFolders'                   => null,
            'createdAt'                             => $createdAt,
            'lastUpdatedAt'                         => $lastUpdated,
            'hasChangedContext'                     => false,
            'activeTabsShouldBeReactive'            => null,
            'capabilities'                          => [],
            'isFileListExpanded'                    => false,
            'browserChipManuallyDisabled'           => false,
            'browserChipManuallyEnabled'            => false,
            'unifiedMode'                           => 'chat',
            'forceMode'                             => null,
            'usageData'                             => null,
            'allAttachedFileCodeChunksUris'         => null,
            'modelConfig'                           => ['modelName' => 'default', 'maxMode' => false],
            'subComposerIds'                        => null,
            'subagentComposerIds'                   => null,
            'capabilityContexts'                    => [],
            'todos'                                 => null,
            'isQueueExpanded'                       => false,
            'hasUnreadMessages'                     => false,
            'gitHubPromptDismissed'                 => false,
            'totalLinesAdded'                       => null,
            'totalLinesRemoved'                     => null,
            'addedFiles'                            => null,
            'removedFiles'                          => null,
            'isDraft'                               => false,
            'isCreatingWorktree'                    => false,
            'isApplyingWorktree'                    => false,
            'isUndoingWorktree'                     => false,
            'applied'                               => null,
            'pendingCreateWorktree'                 => null,
            'worktreeStartedReadOnly'               => null,
            'isBestOfNSubcomposer'                  => false,
            'isBestOfNParent'                       => false,
            'bestOfNJudgeWinner'                    => null,
            'isSpec'                                => false,
            'isProject'                             => false,
            'isSpecSubagentDone'                    => null,
            'isContinuationInProgress'              => false,
            'stopHookLoopCount'                     => null,
            'branches'                              => null,
            'speculativeSummarizationEncryptionKey' => null,
            'isNAL'                                 => null,
            'planModeSuggestionUsed'                => null,
            'debugModeSuggestionUsed'               => null,
            'conversationState'                     => '~',
            'queueItems'                            => null,
            'blobEncryptionKey'                     => null,
            'isAgentic'                             => false,
            'agentBackend'                          => null,
            'latestChatGenerationUUID'              => $lastHeader['bubbleId'] ?? null,
            'subtitle'                              => null,
            'filesChangedCount'                     => 0,
            'context'                               => [
                'composers' => [], 'selectedCommits' => [], 'selectedPullRequests' => [],
                'selectedImages' => [], 'folderSelections' => [], 'fileSelections' => [],
                'selections' => [], 'terminalSelections' => [], 'selectedDocs' => [],
                'externalLinks' => [], 'cursorRules' => [], 'cursorCommands' => [],
                'gitPRDiffSelections' => [], 'subagentSelections' => [], 'browserSelections' => [],
                'mentions' => [
                    'composers' => [], 'selectedCommits' => [], 'selectedPullRequests' => [],
                    'gitDiff' => [], 'gitDiffFromBranchToMain' => [], 'selectedImages' => [],
                    'folderSelections' => [], 'fileSelections' => [], 'terminalFiles' => [],
                    'selections' => [], 'terminalSelections' => [], 'selectedDocs' => [],
                    'externalLinks' => [], 'diffHistory' => [], 'cursorRules' => [],
                    'cursorCommands' => [], 'uiElementSelections' => [], 'consoleLogs' => [],
                    'ideEditorsState' => [], 'gitPRDiffSelections' => [], 'subagentSelections' => [],
                    'browserSelections' => [],
                ],
            ],
        ];
    }

    private function makeBubble(string $bubbleId, int $type, string $text, int $tsMs): array
    {
        $base = [
            '_v'                                 => 3,
            'type'                               => $type,
            'approximateLintErrors'              => [],
            'lints'                              => [],
            'codebaseContextChunks'              => [],
            'commits'                            => [],
            'pullRequests'                       => [],
            'attachedCodeChunks'                 => [],
            'assistantSuggestedDiffs'            => [],
            'gitDiffs'                           => [],
            'interpreterResults'                 => [],
            'images'                             => [],
            'attachedFolders'                    => [],
            'attachedFoldersNew'                 => [],
            'bubbleId'                           => $bubbleId,
            'userResponsesToSuggestedCodeBlocks' => [],
            'suggestedCodeBlocks'                => [],
            'diffsForCompressingFiles'           => [],
            'relevantFiles'                      => [],
            'toolResults'                        => [],
            'notepads'                           => [],
            'capabilities'                       => [],
            'multiFileLinterErrors'              => [],
            'diffHistories'                      => [],
            'recentLocationsHistory'             => [],
            'recentlyViewedFiles'                => [],
            'isAgentic'                          => false,
            'fileDiffTrajectories'               => [],
            'existedSubsequentTerminalCommand'   => false,
            'existedPreviousTerminalCommand'     => false,
            'docsReferences'                     => [],
            'webReferences'                      => [],
            'aiWebSearchResults'                 => [],
            'requestId'                          => '',
            'attachedFoldersListDirResults'      => [],
            'humanChanges'                       => [],
            'attachedHumanChanges'               => false,
            'summarizedComposers'                => [],
            'cursorRules'                        => [],
            'cursorCommands'                     => [],
            'cursorCommandsExplicitlySet'        => false,
            'pastChats'                          => [],
            'pastChatsExplicitlySet'             => false,
            'contextPieces'                      => [],
            'editTrailContexts'                  => [],
            'allThinkingBlocks'                  => [],
            'diffsSinceLastApply'                => [],
            'deletedFiles'                       => [],
            'supportedTools'                     => [],
            'tokenCount'                         => ['inputTokens' => 0, 'outputTokens' => 0],
            'attachedFileCodeChunksMetadataOnly' => [],
            'consoleLogs'                        => [],
            'uiElementPicked'                    => [],
            'isRefunded'                         => false,
            'knowledgeItems'                     => [],
            'documentationSelections'            => [],
            'externalLinks'                      => [],
            'projectLayouts'                     => [],
            'unifiedMode'                        => 2, // numeric enum: 2 = agent
            'capabilityContexts'                 => [],
            'todos'                              => [],
            'createdAt'                          => date('c', (int) ($tsMs / 1000)),
            'mcpDescriptors'                     => [],
            'workspaceUris'                      => [],
            'conversationState'                  => '~',
            'text'                               => $text,
            'isPlanExecution'                    => null,
        ];

        if ($type === 1) {
            $base['richText']     = null;
            $base['context']      = null;
            $base['modelInfo']    = null;
            $base['checkpointId'] = null;
        }
        // type=2 (assistant) text-response bubbles have NO capabilityType/thinkingStyle/thinking keys

        return $base;
    }

    /**
     * Layer 3: Register sessions in per-workspace state.vscdb so they appear
     * in the Cursor sidebar when the project is opened.
     *
     * @param array<string, SessionDTO[]> $sessionsByProject project path => sessions
     */
    protected function writeToWorkspaceDbs(array $sessionsByProject): void
    {
        $wsBase = $this->getWorkspaceStoragePath();
        if (!$wsBase || !is_dir($wsBase)) {
            return;
        }

        // Known workspaces: folder path => storage hashes, and folder name => storage hashes
        $byPath = [];
        $byName = [];
        foreach (glob($wsBase . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'workspace.json') ?: [] as $wjson) {
            $data = json_decode((string) file_get_contents($wjson), true);
            $path = $this->uriToPath(is_array($data) && is_string($data['folder'] ?? null) ? $data['folder'] : '');
            if ($path === '') {
                continue;
            }

            $hash = basename(dirname($wjson));
            $byPath[$path][]           = $hash;
            $byName[basename($path)][] = $hash;
        }

        foreach ($sessionsByProject as $projectPath => $sessions) {
            $path   = $this->comparablePath($projectPath);
            $hashes = $byPath[$path] ?? [];

            // Same folder name elsewhere: only when there's no doubt which workspace is meant
            if ($hashes === [] && count($byName[basename($path)] ?? []) === 1) {
                $hashes = $byName[basename($path)];
            }

            // Without a workspace the session still has its transcript and global entry; it can be
            // imported again once the project has been opened in Cursor
            foreach ($hashes as $hash) {
                $this->registerInWorkspace($wsBase . DIRECTORY_SEPARATOR . $hash . DIRECTORY_SEPARATOR . 'state.vscdb', $sessions);
            }
        }
    }

    /** @param SessionDTO[] $sessions */
    private function registerInWorkspace(string $dbPath, array $sessions): void
    {
        if (!file_exists($dbPath)) {
            return;
        }

        $db = $this->openDb($dbPath);

        $this->inTransaction($db, function () use ($db, $sessions): void {
            $raw = $db->query("SELECT value FROM ItemTable WHERE key = 'composer.composerData'")->fetchColumn();

            // Decoded as objects so Cursor's own {} values don't come back as []
            $state = $raw === false || $raw === null
                ? (object) ['allComposers' => [], 'currentComposerId' => null]
                : json_decode((string) $raw);

            // Not a shape we know: leave Cursor's list alone rather than replace it
            if (!$state instanceof \stdClass || !is_array($state->allComposers ?? [])) {
                return;
            }

            $composers = $state->allComposers ?? [];
            $known     = array_map(fn($c) => $c->composerId ?? null, array_filter($composers, 'is_object'));

            foreach ($sessions as $session) {
                if (!in_array($session->id, $known, true)) {
                    array_unshift($composers, $this->makeWorkspaceEntry($session));
                }
            }

            $state->allComposers = $composers;

            $db->prepare("DELETE FROM ItemTable WHERE key = 'composer.composerData'")->execute();
            $db->prepare("INSERT INTO ItemTable (key, value) VALUES ('composer.composerData', ?)")
                ->execute([Json::encode($state)]);
        });
    }

    /** @return array<string, mixed> */
    private function makeWorkspaceEntry(SessionDTO $session): array
    {
        return [
            'type'                      => 'head',
            'composerId'                => $session->id,
            'createdAt'                 => $session->createdAt->getTimestampMs(),
            'unifiedMode'               => 'chat',
            'forceMode'                 => null,
            'hasUnreadMessages'         => false,
            'totalLinesAdded'           => 0,
            'totalLinesRemoved'         => 0,
            'isArchived'                => false,
            'isDraft'                   => false,
            'isWorktree'                => false,
            'worktreeStartedReadOnly'   => false,
            'isSpec'                    => false,
            'isProject'                 => false,
            'isBestOfNSubcomposer'      => false,
            'numSubComposers'           => 0,
            'referencedPlans'           => [],
            'branches'                  => [],
            'name'                      => $session->title,
            'lastUpdatedAt'             => $session->lastActiveAt->getTimestampMs(),
            'contextUsagePercent'       => null,
            'hasBlockingPendingActions' => false,
            'filesChangedCount'         => 0,
            'subtitle'                  => null,
        ];
    }

    /** The folder a workspace URI points at (file:///c%3A/Work/app), in comparable form; "" for remote ones. */
    private function uriToPath(string $uri): string
    {
        if (!str_starts_with($uri, 'file://')) {
            return '';
        }

        $path = rawurldecode(substr($uri, strlen('file://')));

        // "/c:/Work" → "c:/Work"
        return $this->comparablePath((string) preg_replace('#^/(?=[A-Za-z]:)#', '', $path));
    }

    private function comparablePath(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');

        // Windows and macOS file systems ignore case
        return PHP_OS_FAMILY === 'Linux' ? $path : strtolower($path);
    }

    protected function getStoragePath(): string
    {
        $os  = PlatformPaths::configKey();
        $cfg = config("movez.tools.{$this->toolName()}.storage.{$os}", '');
        return PlatformPaths::expand((string) $cfg);
    }

    private function getGlobalDbPath(): string
    {
        $os  = PlatformPaths::configKey();
        $cfg = config("movez.tools.{$this->toolName()}.global_db.{$os}", '');
        return PlatformPaths::expand((string) $cfg);
    }

    private function getWorkspaceStoragePath(): string
    {
        $os  = PlatformPaths::configKey();
        $cfg = config("movez.tools.{$this->toolName()}.workspace_storage.{$os}", '');
        return PlatformPaths::expand((string) $cfg);
    }

    /**
     * Encode a project path the way Cursor does:
     *   C:\Work\Personal\Flutter\Composer2 → c-Work-Personal-Flutter-Composer2
     *   /Users/me/code/app                 → Users-me-code-app
     */
    private function encodeProjectPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = (string) preg_replace_callback('#^([A-Za-z]):/#', fn($m) => strtolower($m[1]) . '-', $path);

        return trim(str_replace(['/', ' '], '-', $path), '-');
    }

    /**
     * Strip <user_query>...</user_query> wrapper from user message text.
     * Cursor's own exports wrap messages in these tags; we unwrap for the
     * cursorDiskKV bubble text field (display text only).
     */
    private function stripUserQuery(string $text): string
    {
        $text = trim($text);
        if (str_starts_with($text, '<user_query>') && str_ends_with($text, '</user_query>')) {
            $text = substr($text, strlen('<user_query>'), -strlen('</user_query>'));
            $text = trim($text);
        }
        return $text;
    }

    private function uuid4(): string
    {
        $data    = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
