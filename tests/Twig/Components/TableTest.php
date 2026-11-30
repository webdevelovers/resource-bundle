<?php

declare(strict_types=1);

namespace WebDevelovers\ResourceBundle\Tests\Twig\Components;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use WebDevelovers\ResourceBundle\Action\ResourceActionCollector;
use WebDevelovers\ResourceBundle\Index\Action\ActionDefinition;
use WebDevelovers\ResourceBundle\Index\DataProvider\IndexDataProviderInterface;
use WebDevelovers\ResourceBundle\Index\DataProvider\Option\FilterOptionProviderInterface;
use WebDevelovers\ResourceBundle\Index\DataProvider\Result\IndexResult;
use WebDevelovers\ResourceBundle\Index\Definition\IndexDefinitionInterface;
use WebDevelovers\ResourceBundle\Index\Definition\View\TableViewDefinition;
use WebDevelovers\ResourceBundle\Index\Registry\IndexRegistryInterface;
use WebDevelovers\ResourceBundle\Index\State\IndexStateNormalizerInterface;
use WebDevelovers\ResourceBundle\Index\View\IndexViewFactoryInterface;
use WebDevelovers\ResourceBundle\Twig\Components\Table;

use function array_map;
use function count;

final class TableTest extends TestCase
{
    private function createTable(IndexResult $result): Table
    {
        $definition = $this->createStub(IndexDefinitionInterface::class);
        $definition->method('getFilters')->willReturn([]);
        $definition->method('getSorts')->willReturn([]);

        $registry = $this->createStub(IndexRegistryInterface::class);
        $registry->method('get')->willReturn($definition);

        $stateNormalizer = $this->createStub(IndexStateNormalizerInterface::class);
        $stateNormalizer->method('normalize')->willReturnArgument(0);

        $dataProvider = $this->createStub(IndexDataProviderInterface::class);
        $dataProvider->method('provide')->willReturn($result);

        $viewFactory = $this->createStub(IndexViewFactoryInterface::class);
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn(new RouteCollection());
        $filterOptionProvider = $this->createStub(FilterOptionProviderInterface::class);
        $actionCollector = new ResourceActionCollector(
            $router,
            $this->createStub(ContainerInterface::class),
        );

        return new Table(
            $registry,
            $stateNormalizer,
            $dataProvider,
            $viewFactory,
            $router,
            $filterOptionProvider,
            $actionCollector,
        );
    }

    /** @param list<string> $ids */
    private function createResult(array $ids): IndexResult
    {
        $items = array_map(
            static fn (string $id) => new class ($id) {
                public function __construct(private readonly string $id)
                {
                }

                public function getId(): string
                {
                    return $this->id;
                }
            },
            $ids,
        );

        return new IndexResult($items, 1, 25, count($items));
    }

    public function testMountSeedsCurrentPageSelectionWithFalse(): void
    {
        $table = $this->createTable($this->createResult(['1', '2', '3']));

        $table->mount('members', 'member');

        $this->assertSame(['1' => false, '2' => false, '3' => false], $table->selectedIds);
        $this->assertSame(0, $table->selectedCount);
    }

    public function testSelectingASingleRowUpdatesSelectedCountAndBulkContext(): void
    {
        $table = $this->createTable($this->createResult(['1', '2', '3']));
        $table->mount('members', 'member');

        // Simulate the LiveComponent hydrator writing to the nested
        // "selectedIds.2" model path after a single row checkbox is toggled.
        $table->selectedIds['2'] = true;
        $table->updateSelectedCount();

        $this->assertSame(1, $table->selectedCount);
        $this->assertSame(['2'], $table->getSelectedIdsList());

        $bulkContext = $table->getBulkContext();
        $this->assertSame('manual', $bulkContext['scope']);
        $this->assertSame(1, $bulkContext['count']);
        $this->assertSame(['2'], $bulkContext['ids']);
    }

    public function testUncheckingSelectAllOnPageClearsPreviouslySelectedRows(): void
    {
        $table = $this->createTable($this->createResult(['1', '2', '3']));
        $table->mount('members', 'member');

        // Manually select a few rows first.
        $table->selectedIds['1'] = true;
        $table->selectedIds['2'] = true;
        $table->updateSelectedCount();

        // Select "all on page": still fine, every row ends up selected.
        $table->allSelectedOnPage = true;
        $table->onAllSelectedOnPageChanged();
        $this->assertSame(3, $table->selectedCount);

        // Now unselect "all on page": the originally manually selected rows
        // must not remain selected.
        $table->allSelectedOnPage = false;
        $table->onAllSelectedOnPageChanged();

        $this->assertSame(0, $table->selectedCount);
        $this->assertSame([], $table->getSelectedIdsList());
    }

    public function testGetBulkContextDefaultsToAllScopeWhenNothingSelected(): void
    {
        $table = $this->createTable($this->createResult(['1', '2', '3']));
        $table->mount('members', 'member');

        $bulkContext = $table->getBulkContext();

        $this->assertSame('all', $bulkContext['scope']);
        $this->assertSame(3, $bulkContext['count']);
    }

    public function testItemActionsAreResolvedFromTableViewDefinitionAndRespectGrantedPermissions(): void
    {
        $routes = new RouteCollection();
        $routes->add('member_show', new Route('/member/{id}'));
        $routes->add('member_delete', new Route('/member/{id}/delete'));

        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($routes);
        $router->method('generate')->willReturnCallback(
            static fn (string $name, array $params = []) => '/generated/' . $name . '/' . ($params['id'] ?? ''),
        );

        $itemActions = [
            new ActionDefinition(name: 'show', label: 'Show', icon: 'tabler:eye', route: 'show'),
            new ActionDefinition(name: 'update', label: 'Update', icon: 'tabler:pencil', route: 'update'),
            new ActionDefinition(name: 'delete', label: 'Delete', icon: 'tabler:trash', route: 'delete', options: ['method' => 'DELETE']),
        ];

        $view = new TableViewDefinition(
            itemActions: $itemActions,
            primaryItemAction: 'show',
        );

        $definition = $this->createStub(IndexDefinitionInterface::class);
        $definition->method('getFilters')->willReturn([]);
        $definition->method('getSorts')->willReturn([]);
        $definition->method('hasView')->willReturn(true);
        $definition->method('getView')->willReturn($view);

        $registry = $this->createStub(IndexRegistryInterface::class);
        $registry->method('get')->willReturn($definition);

        $stateNormalizer = $this->createStub(IndexStateNormalizerInterface::class);
        $stateNormalizer->method('normalize')->willReturnArgument(0);

        $result = $this->createResult(['1']);
        $dataProvider = $this->createStub(IndexDataProviderInterface::class);
        $dataProvider->method('provide')->willReturn($result);

        $viewFactory = $this->createStub(IndexViewFactoryInterface::class);
        $filterOptionProvider = $this->createStub(FilterOptionProviderInterface::class);
        $actionCollector = new ResourceActionCollector(
            $router,
            $this->createStub(ContainerInterface::class),
        );

        $table = new Table(
            $registry,
            $stateNormalizer,
            $dataProvider,
            $viewFactory,
            $router,
            $filterOptionProvider,
            $actionCollector,
        );

        // "update" is denied, "show"/"delete" are granted: simulates the
        // generic permission check `{resourceAlias}.{action name}`.
        $authorizationChecker = new class {
            public function isGranted(string $attribute): bool
            {
                return $attribute !== 'member.update';
            }
        };
        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static fn (string $id) => match ($id) {
                'security.authorization_checker' => $authorizationChecker,
                'router' => $router,
                default => null,
            },
        );
        $container->method('has')->willReturn(true);
        $table->setContainer($container);

        $table->mount(
            'members',
            'member',
            routes: ['show' => 'member_show', 'update' => 'member_update_missing', 'delete' => 'member_delete'],
        );

        $this->assertTrue($table->hasItemActions());

        $resource = $result->items[0];
        $resolvedActions = $table->getItemActionsFor($resource);

        $names = array_map(static fn (array $entry) => $entry['action']->getName(), $resolvedActions);

        // "update" route is not configured at all, and would be denied anyway.
        $this->assertSame(['show', 'delete'], $names);
        $this->assertSame('/generated/member_show/1', $table->getPrimaryItemActionUrlFor($resource));
    }
}
