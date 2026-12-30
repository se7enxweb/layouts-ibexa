<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence\MongoDb;

use Doctrine\DBAL\DriverManager;
use Ibexa\Core\Base\Container\Compiler\Storage\Legacy\MongoDbServicesPass;
use Ibexa\Core\Persistence\Legacy\MongoDb\ServiceSwitch;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Netgen\Bundle\LayoutsBundle\NetgenLayoutsBundle;
use Netgen\Bundle\LayoutsIbexaBundle\NetgenLayoutsIbexaBundle;
use Netgen\Layouts\Ibexa\Persistence\MongoDb\RowStorage;
use Netgen\Layouts\Ibexa\Persistence\MongoDb\TransactionHandler;
use Netgen\Layouts\Persistence\Doctrine\TransactionHandler as SqlTransactionHandler;
use Netgen\Layouts\Persistence\Exponential\SqlRowStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveTaggedIteratorArgumentPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

use function class_exists;
use function dirname;

/**
 * The container is the same for all databases; the address decides which services it gives. No server is asked.
 */
#[CoversClass(RowStorage::class)]
#[CoversClass(TransactionHandler::class)]
final class ServicesTest extends TestCase
{
    /**
     * @param class-string $rowStorage
     * @param class-string $transactionHandler
     */
    #[DataProvider('provideTheAddressDecidesCases')]
    public function testTheAddressDecides(?string $address, string $rowStorage, string $transactionHandler): void
    {
        if (!class_exists(ServiceSwitch::class)) {
            self::markTestSkipped('This version of the content kernel cannot use MongoDB');
        }

        $container = new ContainerBuilder();
        $this->load($container, dirname($this->getFileName(ServiceSwitch::class), 4) . '/Resources/settings/storage_engines/legacy/mongodb.yml');
        $this->load($container, dirname($this->getFileName(NetgenLayoutsBundle::class)) . '/Resources/config/services/api.yaml');
        $this->load($container, dirname($this->getFileName(NetgenLayoutsBundle::class)) . '/Resources/config/services/storage.yaml');
        $this->load($container, dirname($this->getFileName(NetgenLayoutsIbexaBundle::class)) . '/Resources/config/mongodb/services.yaml');

        $connection = DriverManager::getConnection(
            $address !== null ?
                ['driverClass' => MongoDbDriver::class, 'mongodb_url' => $address] :
                ['driver' => 'pdo_sqlite', 'memory' => true],
        );
        $container->set('ibexa.persistence.connection', $connection);
        $container->set('database_connection', $connection);

        new ResolveClassPass()->process($container);
        new MongoDbServicesPass()->process($container);
        new ResolveTaggedIteratorArgumentPass()->process($container);

        self::assertInstanceOf($rowStorage, $container->get('netgen_layouts.persistence.exponential.row_storage'));
        self::assertInstanceOf($transactionHandler, $container->get('netgen_layouts.persistence.transaction_handler'));
    }

    /**
     * @return iterable<string, array{string|null, class-string, class-string}>
     */
    public static function provideTheAddressDecidesCases(): iterable
    {
        yield 'SQLite' => [null, SqlRowStorage::class, SqlTransactionHandler::class];

        yield 'MongoDB' => ['mongodb://127.0.0.1:27017/never_asked', RowStorage::class, TransactionHandler::class];
    }

    private function load(ContainerBuilder $container, string $fileName): void
    {
        new YamlFileLoader($container, new FileLocator(dirname($fileName)))->load($fileName);
    }

    /**
     * @param class-string $className
     */
    private function getFileName(string $className): string
    {
        return (string) new ReflectionClass($className)->getFileName();
    }
}
