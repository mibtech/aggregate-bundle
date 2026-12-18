<?php

namespace Mibtech\FoundryBundle\Chat;

use ApiPlatform\Metadata\IriConverterInterface;
use Mibtech\FoundryBundle\Chat\Dto\ChatFileInput;
use Mibtech\FoundryBundle\Chat\Entity\Conversation;
use Mibtech\FoundryBundle\Chat\Entity\ConversationFile;
use Mibtech\FoundryBundle\Chat\Enum\ConversationMessagePartType;
use Mibtech\FoundryBundle\Chat\Repository\ConversationFileRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class ChatFiles
{
    public const int MAX_FILES = 5;

    public const int MAX_BYTES = 10 * 1024 * 1024;

    public const array IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public const string PDF = 'application/pdf';

    public const string CSV = 'text/csv';

    public const array SPREADSHEETS = [self::CSV, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.ms-excel'];

    private const array CODE_EXECUTION_RESULTS = ['bash_code_execution_tool_result', 'code_execution_tool_result'];

    public function __construct(
        private Claude $claude,
        private ConversationFileRepository $files,
        private IriConverterInterface $iris,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public static function typeOf(string $content, string $filename): string
    {
        $type = (string) (new \finfo(\FILEINFO_MIME_TYPE))->buffer($content);
        if (\in_array($type, ['text/plain', self::CSV, 'application/csv'], true) && 'csv' === strtolower(pathinfo($filename, \PATHINFO_EXTENSION))) {
            return self::CSV;
        }

        return $type;
    }

    public static function accepts(string $type, bool $codeExecution): bool
    {
        return \in_array($type, [...self::IMAGES, self::PDF], true) || ($codeExecution && \in_array($type, self::SPREADSHEETS, true));
    }

    public static function decodeDataUrl(?string $url): ?string
    {
        if (null === $url || 1 !== preg_match('#^data:[^,;]*(?:;[^,;]+)*;base64,#', $url, $prefix)) {
            return null;
        }
        $content = base64_decode(substr($url, \strlen($prefix[0])), true);

        return false === $content ? null : $content;
    }

    public static function cleanFilename(string $filename): string
    {
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', basename(str_replace('\\', '/', $filename))));
        $name = mb_strcut($name, 0, 255);

        return '' === $name || '.' === $name || '..' === $name ? 'file' : $name;
    }

    /** @return array<string, mixed>|null */
    public static function block(FileRef $file, bool $codeExecution): ?array
    {
        $fileId = $file->anthropicFileId;

        return match (true) {
            null === $fileId => null,
            \in_array($file->mediaType, self::IMAGES, true) => ['type' => 'image', 'source' => ['type' => 'file', 'file_id' => $fileId]],
            self::PDF === $file->mediaType => ['type' => 'document', 'source' => ['type' => 'file', 'file_id' => $fileId], 'title' => $file->filename, 'citations' => ['enabled' => true]],
            $codeExecution && \in_array($file->mediaType, self::SPREADSHEETS, true) => ['type' => 'container_upload', 'file_id' => $fileId],
            default => null,
        };
    }

    /** @return list<ConversationFile> */
    public function attach(Conversation $conversation, ChatFileInput ...$inputs): array
    {
        $now = $this->clock->now();
        $files = [];
        foreach ($inputs as $input) {
            $content = (string) $input->content();
            $filename = $input->cleanFilename();
            $file = new ConversationFile($conversation, $filename, self::typeOf($content, $filename), $content, null, $now);
            $files[] = $file;
        }

        return $files;
    }

    /** @return array{type: string, mediaType: string, filename: string, url: string} */
    public function part(ConversationFile $file): array
    {
        return ['type' => ConversationMessagePartType::File->value, 'mediaType' => $file->getMediaType(), 'filename' => $file->getFilename(), 'url' => (string) $this->iris->getIriFromResource($file)];
    }

    /**
     * Sends to Anthropic each file of the conversation not sent yet; only those are read with their content.
     *
     * @return list<FileRef>
     */
    public function upload(Conversation $conversation): array
    {
        $refs = [];
        foreach ($this->files->refsOf($conversation) as $file) {
            if (null === $file->anthropicFileId) {
                $file = $file->sentAs($this->claude->upload($this->files->contentOf($file), $file->filename, $file->mediaType));
                $this->files->rememberUpload($file, (string) $file->anthropicFileId);
            }
            $refs[] = $file;
        }

        return $refs;
    }

    /**
     * @param list<array<string, mixed>> $content a reply of the model, as the API wrote it
     *
     * @return list<ConversationFile> the files its code execution created, kept
     */
    public function created(Conversation $conversation, array $content): array
    {
        $files = [];
        foreach ($content as $block) {
            if (!\in_array($block['type'], self::CODE_EXECUTION_RESULTS, true)) {
                continue;
            }
            foreach ($block['content']['content'] ?? [] as $output) {
                $file = \is_string($output['file_id'] ?? null) ? $this->download($conversation, $output['file_id']) : null;
                if (null !== $file) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    private function download(Conversation $conversation, string $fileId): ?ConversationFile
    {
        try {
            [$filename, $content] = $this->claude->download($fileId, self::MAX_BYTES);
        } catch (\Throwable $failure) {
            $this->logger->error('Chat file {file} that the model created was not kept: {error}', ['file' => $fileId, 'error' => $failure->getMessage(), 'exception' => $failure]);
            try {
                $this->claude->delete($fileId);
            } catch (\Throwable $deleteFailure) {
                $this->logger->error('Chat file {file} that the model created and was not kept is still at Anthropic: {error}', ['file' => $fileId, 'error' => $deleteFailure->getMessage(), 'exception' => $deleteFailure]);
            }

            return null;
        }
        $filename = self::cleanFilename($filename);
        $file = new ConversationFile($conversation, $filename, self::typeOf($content, $filename), $content, $fileId, $this->clock->now());
        $this->files->insert($file);

        return $file;
    }
}
