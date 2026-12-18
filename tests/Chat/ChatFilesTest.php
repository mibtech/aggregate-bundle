<?php

namespace Mibtech\FoundryBundle\Tests\Chat;

use Doctrine\DBAL\Connection;
use Mibtech\FoundryBundle\Chat\ChatStream;
use Mibtech\FoundryBundle\Tests\Fixtures\Chat\ScriptedAnthropic;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\User;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ChatFilesTest extends ChatServerTestCase
{
    private const string ANA = 'ana@example.com';

    private const string BOB = 'bob@example.com';

    private const string PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";

    protected function setUp(): void
    {
        parent::setUp();
        self::persist(new User(self::ANA, ['ROLE_USER'], 'Ana Benali'), new User(self::BOB, ['ROLE_USER'], 'Bob'));
    }

    public function testAnAttachedPdfAndImageGoToTheModelAsFilesAndGoBackWithTheirQuestionOnLaterTurns(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('files', files: [self::file('report.pdf', self::PDF), self::file('photo.png', self::png())]))->read()));
        $start = $parts[0]['messageMetadata'];

        self::assertMatchesRegularExpression('/^document:file_up_\d:cited,image:file_up_\d$/', self::text($parts), 'a PDF is a document whose passages can be cited, an image an image, both by their file at Anthropic');
        $question = $this->read($start['userMessage']);
        [$pdf, $image, $text] = $question['parts'];
        self::assertSame(['type' => 'file', 'mediaType' => 'application/pdf', 'filename' => 'report.pdf'], array_diff_key($pdf, ['url' => true]));
        self::assertSame(['type' => 'file', 'mediaType' => 'image/png', 'filename' => 'photo.png'], array_diff_key($image, ['url' => true]));
        self::assertSame(['type' => 'text', 'text' => 'files'], $text);
        self::assertMatchesRegularExpression('#^/conversation_files/[0-9a-f]{32}$#', $pdf['url']);

        $download = $this->request('GET', $pdf['url'], self::ANA, headers: ['Accept' => '*/*']);
        self::assertSame(200, $download->getStatusCode());
        self::assertSame(self::PDF, $download->getContent());
        self::assertSame('application/pdf', $download->getHeaders()['content-type'][0]);
        self::assertSame('attachment; filename=report.pdf', $download->getHeaders()['content-disposition'][0]);
        self::assertSame('nosniff', $download->getHeaders()['x-content-type-options'][0]);
        self::assertSame(404, $this->request('GET', $pdf['url'], self::BOB, headers: ['Accept' => '*/*'])->getStatusCode(), 'another person\'s file is not found');

        $later = self::visible(SseReader::parts($this->reader($this->send('files', $start['conversation']))->read()));
        self::assertSame(self::text($parts), self::text($later), 'the files go back to the model with their question, as they were sent');
    }

    public function testASpreadsheetGoesIntoTheCodeExecutionContainer(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('files', files: [self::file('sales.csv', "region,amount\nNorth,12\nSouth,30\n")]))->read()));

        self::assertMatchesRegularExpression('/^container_upload:file_up_\d$/', self::text($parts));
        $question = $this->read($parts[0]['messageMetadata']['userMessage']);
        self::assertSame('text/csv', $question['parts'][0]['mediaType'], 'a text file named .csv is a CSV');

        $parts = self::visible(SseReader::parts($this->reader($this->send('files', files: [self::file('sales.xlsx', self::xlsx())]))->read()));
        self::assertMatchesRegularExpression('/^container_upload:file_up_\d$/', self::text($parts));
        $question = $this->read($parts[0]['messageMetadata']['userMessage']);
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $question['parts'][0]['mediaType']);
    }

    public function testMoreThanFiveFilesAreRefusedBeforeAnyIsRead(): void
    {
        $response = $this->send('files', files: array_fill(0, 6, ['filename' => 'a.png', 'url' => 'not a data URL']));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['files'], array_column($response->toArray(false)['violations'], 'propertyPath'), 'only the count is reported');
    }

    public function testAFileTheModelCreatedThatIsNotKeptIsDeletedAtAnthropic(): void
    {
        @unlink(ScriptedAnthropic::deletedLog());
        $parts = self::visible(SseReader::parts($this->reader($this->send('bigchart'))->read()));

        self::assertSame([], array_values(array_filter($parts, static fn (array $part): bool => 'file' === $part['type'])), 'a file above 10 MB is not kept');
        self::assertSame(ScriptedAnthropic::BIG_FILE."\n", (string) @file_get_contents(ScriptedAnthropic::deletedLog()));
    }

    public function testAFileOfAnotherKindOrNotADataUrlIsRefused(): void
    {
        $response = $this->send('files', files: [self::file('page.pdf', '<html><script>alert(1)</script></html>'), ['filename' => 'a.png', 'url' => 'https://example.com/a.png']]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['files[0].url', 'files[1].url'], array_column($response->toArray(false)['violations'], 'propertyPath'), 'the type is read from the content, not from the name or the URL');
    }

    public function testAnAnswerCitingAnAttachedDocumentStreamsAndKeepsTheCitationAsASourceDocument(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('cite', files: [self::file('report.pdf', self::PDF)]))->read()));
        $source = [
            'type' => 'source-document',
            'sourceId' => 'd0',
            'mediaType' => 'application/pdf',
            'title' => 'report.pdf',
            'filename' => 'report.pdf',
            'providerMetadata' => ['anthropic' => ['type' => 'page_location', 'cited_text' => 'Total: 42', 'document_index' => 0, 'document_title' => 'report.pdf', 'end_page_number' => 3, 'start_page_number' => 2]],
        ];

        $types = array_column($parts, 'type');
        self::assertSame(['text-start', 'text-delta', 'text-delta', 'text-end', 'source-document'], \array_slice($types, 2, 5), 'the source follows the text that cites it');
        self::assertSame(self::withSortedMetadata($source), self::withSortedMetadata($parts[6]));
        self::assertSame('The total is 42. Done.', self::text($parts));

        $answer = $this->read($parts[0]['messageMetadata']['message']);
        self::assertSame([['type' => 'step-start'], ['type' => 'text', 'text' => 'The total is 42. Done.', 'state' => 'done'], self::withSortedMetadata($source)], [$answer['parts'][0], $answer['parts'][1], self::withSortedMetadata($answer['parts'][2])]);
    }

    public function testAFileTheModelCreatesStreamsAsAFilePartThatOnlyItsOwnerDownloads(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('chart'))->read()));
        $files = array_values(array_filter($parts, static fn (array $part): bool => 'file' === $part['type']));

        self::assertCount(1, $files);
        self::assertSame(['type' => 'file', 'mediaType' => 'image/png', 'filename' => 'chart.png'], array_diff_key($files[0], ['url' => true]));
        $answer = $this->read($parts[0]['messageMetadata']['message']);
        self::assertContains($files[0], $answer['parts'], 'the answer keeps the file part it streamed');

        $download = $this->request('GET', $files[0]['url'], self::ANA, headers: ['Accept' => '*/*']);
        self::assertSame(200, $download->getStatusCode());
        self::assertSame(base64_decode(ScriptedAnthropic::CHART_PNG, true), $download->getContent());
        self::assertSame('image/png', $download->getHeaders()['content-type'][0]);
        self::assertSame(404, $this->request('GET', $files[0]['url'], self::BOB, headers: ['Accept' => '*/*'])->getStatusCode(), 'another person\'s file is not found');
        self::assertSame(401, $this->http->request('GET', $files[0]['url'], ['headers' => ['Accept' => '*/*']])->getStatusCode());

        $again = self::visible(SseReader::parts($this->reader($this->send('chart', $parts[0]['messageMetadata']['conversation']))->read()));
        self::assertStringContainsString('In container_chart.', self::text($again), 'the next call runs in the container that holds the files');
    }

    public function testCodeExecutionStreamsAndKeepsAProviderExecutedToolPartWithItsInputAndOutput(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('chart'))->read()));

        $input = ['type' => 'bash_code_execution', 'command' => 'python chart.py'];
        // Code execution's result as the API wrote it, in the order the SDK keeps its fields.
        $output = [
            'type' => 'bash_code_execution_result',
            'content' => [['type' => 'bash_code_execution_output', 'file_id' => ScriptedAnthropic::CHART_FILE]],
            'return_code' => 0, 'stderr' => '', 'stdout' => '',
        ];
        self::assertSame([
            ['type' => 'tool-input-start', 'toolCallId' => 'srvtoolu_chart', 'toolName' => 'code_execution', 'providerExecuted' => true, 'dynamic' => true],
            ['type' => 'tool-input-available', 'toolCallId' => 'srvtoolu_chart', 'toolName' => 'code_execution', 'input' => $input, 'providerExecuted' => true, 'dynamic' => true],
            ['type' => 'tool-output-available', 'toolCallId' => 'srvtoolu_chart', 'output' => $output, 'providerExecuted' => true, 'dynamic' => true],
        ], self::toolChunks($parts), 'as the AI SDK\'s Anthropic provider streams it: the bash call of code execution, its input typed');
        self::assertSame('Here is the chart.', self::text($parts));

        $answer = $this->read($parts[0]['messageMetadata']['message']);
        self::assertSame(
            [['type' => 'dynamic-tool', 'toolCallId' => 'srvtoolu_chart', 'toolName' => 'code_execution', 'state' => 'output-available', 'input' => $input, 'providerExecuted' => true, 'output' => $output]],
            array_values(array_filter($answer['parts'], static fn (array $part): bool => 'dynamic-tool' === $part['type'])),
            'the answer keeps the call beside the file it created',
        );
        self::assertSame(['step-start', 'dynamic-tool', 'text', 'file'], array_column($answer['parts'], 'type'), 'a created file still comes once the call to the model ends');
    }

    public function testCodeExecutionsTextIsCutInThePartsAndKeptWholeInTheTurnRecord(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('loudrun'))->read()));

        $output = self::toolChunks($parts)[2]['output'];
        self::assertSame(ChatStream::SERVER_OUTPUT_BYTES, \strlen($output['stdout']));
        self::assertSame(str_repeat('é', ChatStream::SERVER_OUTPUT_BYTES / 2), $output['stdout'], 'cut between characters');
        self::assertSame(['warning', true], [$output['stderr'], $output['truncated']]);
        $answer = $this->read($parts[0]['messageMetadata']['message']);
        self::assertSame($output, $answer['parts'][1]['output']);

        $record = json_decode((string) self::em()->getConnection()->fetchOne('SELECT turn_record FROM conversation_message WHERE id = ?', [(int) basename($parts[0]['messageMetadata']['message'])]), true);
        self::assertStringContainsString(str_repeat('é', 3000), $record[0]['content'], 'the model gets the whole output back');
    }

    public function testAFailedCodeExecutionEndsItsToolPartInError(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('failedrun'))->read()));

        $error = '{"type":"bash_code_execution_tool_result_error","errorCode":"execution_time_exceeded"}';
        self::assertSame(
            ['type' => 'tool-output-error', 'toolCallId' => 'srvtoolu_failed', 'errorText' => $error, 'providerExecuted' => true, 'dynamic' => true],
            self::toolChunks($parts)[2],
        );
        $answer = $this->read($parts[0]['messageMetadata']['message']);
        self::assertSame(
            ['type' => 'dynamic-tool', 'toolCallId' => 'srvtoolu_failed', 'toolName' => 'code_execution', 'state' => 'output-error', 'input' => ['type' => 'bash_code_execution', 'command' => 'python slow.py'], 'providerExecuted' => true, 'errorText' => $error],
            $answer['parts'][1],
        );
        self::assertSame('complete', $answer['status'], 'the model goes on after its code failed');
    }

    public function testATurnThatPausesGoesOnInTheContainerItStarted(): void
    {
        $parts = self::visible(SseReader::parts($this->reader($this->send('pausedchart'))->read()));

        self::assertSame('Running. Went on in container_chart.', self::text($parts), 'without the container, the files made earlier in the turn would be lost');
    }

    public function testAnExpiredContainerIsDroppedAndTheCallRunsAgainInANewOne(): void
    {
        $first = self::visible(SseReader::parts($this->reader($this->send('hello'))->read()));
        $conversation = $first[0]['messageMetadata']['conversation'];
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $connection->executeStatement("UPDATE conversation SET container_id = 'container_gone', container_expires_at = '2099-01-01T00:00:00Z' WHERE id = ?", [(int) basename($conversation)]);

        $parts = self::visible(SseReader::parts($this->reader($this->send('expired', $conversation))->read()));

        self::assertSame('In a new container.', self::text($parts));
        self::assertNull($connection->fetchOne('SELECT container_id FROM conversation WHERE id = ?', [(int) basename($conversation)]));
    }

    /**
     * @param list<array<string, string>> $files
     */
    private function send(string $text, ?string $conversation = null, array $files = []): ResponseInterface
    {
        return $this->request('POST', '/conversation_messages', self::ANA, [
            'conversation' => $conversation,
            'clientReference' => uniqid('ref-', true),
            'text' => $text,
            'files' => $files,
            'context' => ['locale' => 'en', 'timezone' => 'UTC'],
        ]);
    }

    /** @return array<string, mixed> */
    private function read(string $iri): array
    {
        return $this->request('GET', $iri, self::ANA, headers: ['Accept' => 'application/ld+json'])->toArray();
    }

    /** @return array{filename: string, url: string} */
    private static function file(string $filename, string $content): array
    {
        return ['filename' => $filename, 'url' => 'data:application/octet-stream;base64,'.base64_encode($content)];
    }

    private static function xlsx(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sales" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>North</t></is></c><c r="B1"><v>12</v></c></row></sheetData></worksheet>');
        $zip->close();
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }

    private static function png(): string
    {
        return (string) base64_decode(ScriptedAnthropic::CHART_PNG, true);
    }

    /**
     * @param list<array<string, mixed>> $parts
     *
     * @return list<array<string, mixed>>
     */
    private static function visible(array $parts): array
    {
        return array_values(array_filter($parts, static fn (array $part): bool => 'data-status' !== $part['type']));
    }

    /**
     * @param list<array<string, mixed>> $parts
     *
     * @return list<array<string, mixed>>
     */
    private static function toolChunks(array $parts): array
    {
        return array_values(array_filter($parts, static fn (array $part): bool => str_starts_with($part['type'], 'tool-')));
    }

    /** @param list<array<string, mixed>> $parts */
    private static function text(array $parts): string
    {
        return implode('', array_column(array_filter($parts, static fn (array $part): bool => 'text-delta' === $part['type']), 'delta'));
    }

    /**
     * @param array<string, mixed> $part
     *
     * @return array<string, mixed>
     */
    private static function withSortedMetadata(array $part): array
    {
        ksort($part['providerMetadata']['anthropic']);

        return $part;
    }
}
