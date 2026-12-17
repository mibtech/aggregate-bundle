<?php

namespace Mibtech\FoundryBundle\Tests\Api;

use ApiPlatform\Test\ApiTestCase;
use ApiPlatform\Test\Client;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

abstract class FoundryApiTestCase extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::em();
        $schema = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
    }

    protected static function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        \assert($em instanceof EntityManagerInterface);

        return $em;
    }

    /** @param object|list<object> ...$entities */
    protected static function persist(object|array ...$entities): void
    {
        foreach ($entities as $entity) {
            foreach (\is_array($entity) ? $entity : [$entity] as $one) {
                self::em()->persist($one);
            }
        }
        self::em()->flush();
    }

    protected static function client(string $user = 'user'): Client
    {
        return self::createClient(defaultOptions: ['auth_basic' => [$user, $user], 'headers' => ['Accept' => 'application/ld+json']]);
    }

    /** @return array<string, mixed> */
    protected static function get(string $uri, string $user = 'user'): array
    {
        return self::client($user)->request('GET', $uri)->toArray();
    }

    /** @param array<string, mixed> $input */
    protected static function console(array $input): string
    {
        $kernel = self::$kernel;
        \assert(null !== $kernel);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $status = $application->run(new ArrayInput($input), $output);
        $text = $output->fetch();
        self::assertSame(0, $status, $text);

        return $text;
    }
}
