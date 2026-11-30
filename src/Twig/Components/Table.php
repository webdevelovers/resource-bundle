<?php

declare(strict_types=1);

namespace WebDevelovers\ResourceBundle\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\RouterInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use WebDevelovers\ResourceBundle\Action\ResourceActionCollector;
use WebDevelovers\ResourceBundle\Action\ResourceActionDescriptor;
use WebDevelovers\ResourceBundle\Action\ResourceActionType;
use WebDevelovers\ResourceBundle\Index\Action\ActionDefinitionInterface;
use WebDevelovers\ResourceBundle\Index\DataProvider\IndexDataProviderInterface;
use WebDevelovers\ResourceBundle\Index\DataProvider\Option\FilterOptionProviderInterface;
use WebDevelovers\ResourceBundle\Index\DataProvider\Result\IndexResult;
use WebDevelovers\ResourceBundle\Index\Definition\IndexDefinitionInterface;
use WebDevelovers\ResourceBundle\Index\Definition\View\TableViewDefinition;
use WebDevelovers\ResourceBundle\Index\Registry\IndexRegistryInterface;
use WebDevelovers\ResourceBundle\Index\State\IndexState;
use WebDevelovers\ResourceBundle\Index\State\IndexStateNormalizerInterface;
use WebDevelovers\ResourceBundle\Index\View\IndexViewInterface;
use WebDevelovers\ResourceBundle\Index\View\IndexViewFactoryInterface;

use function array_key_exists;
use function array_values;
use function ceil;
use function count;
use function intdiv;
use function is_array;
use function json_decode;
use function max;
use function min;

#[AsLiveComponent('resource_crud_index_table', template: '@WebDeveloversResource/components/table.html.twig')]
final class Table extends AbstractController
{
    use DefaultActionTrait;

    #[LiveProp]
    public string $index;

    #[LiveProp]
    public string $resourceAlias;

    #[LiveProp]
    public string|null $section = null;

    #[LiveProp]
    public string|null $routeNamePrefix = null;

    /** @var array<string, mixed> */
    #[LiveProp]
    public array $vars = [];

    #[LiveProp]
    public string $title = '';

    /** @var array<string, string> */
    #[LiveProp]
    public array $routes = [];

    #[LiveProp]
    public string $template = 'crud/index.html.twig';

    /** @var array<int, array<string, mixed>> */
    #[LiveProp(writable: true, url: true)]
    public array $criteria = [];

    /** @var array<string, string> */
    #[LiveProp(writable: true, url: true)]
    public array $sort = [];

    #[LiveProp(writable: true, url: true)]
    public int $page = 1;

    #[LiveProp(writable: true, url: true)]
    public int $perPage = 25;

    #[LiveProp(writable: true, url: true)]
    public int $offset = 0;

    #[LiveProp(writable: true, url: true)]
    public string $view = 'table';

    /** @var array<string, mixed> */
    #[LiveProp(writable: true)]
    public array $selectedIds = [];

    #[LiveProp]
    public int $selectedCount = 0;

    /**
     * Mirrors "every item on the current page is selected" as a real writable
     * model, so the header checkbox state is synced the same reliable way as
     * the row checkboxes (data-model), instead of relying on the generic DOM
     * diffing of a plain, unbound checkbox (which can keep a stale "checked"
     * state, e.g. after "clear selection").
     */
    #[LiveProp(writable: true, onUpdated: 'onAllSelectedOnPageChanged')]
    public bool $allSelectedOnPage = false;

    #[LiveProp(writable: true, onUpdated: 'applyPagination')]
    public int $firstItemInput = 1;

    #[LiveProp(writable: true, onUpdated: 'applyPagination')]
    public int $lastItemInput = 1;

    public function __construct(
        private readonly IndexRegistryInterface $indexRegistry,
        private readonly IndexStateNormalizerInterface $stateNormalizer,
        private readonly IndexDataProviderInterface $dataProvider,
        private readonly IndexViewFactoryInterface $viewFactory,
        private readonly RouterInterface $router,
        private readonly FilterOptionProviderInterface $filterOptionProvider,
        private readonly ResourceActionCollector $actionCollector,
    ) {
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'selectedIds') {
            $this->selectedIds = $value;
            $this->updateSelectedCount();
        }
    }

    /**
     * Keeps the selection-related state (count, "select all on page" checkbox)
     * fresh before every render, regardless of which action triggered it
     * (pagination, sorting, filtering, selection, ...).
     */
    #[PreReRender]
    public function refreshSelectionState(): void
    {
        $this->updateSelectedCount();
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<string, string> $routes
     * @param array<int, array<string, mixed>> $criteria
     * @param array<string, string> $sort
     */
    public function mount(
        string $index,
        string $resourceAlias,
        string|null $section = null,
        string|null $routeNamePrefix = null,
        array $vars = [],
        string $title = '',
        array $routes = [],
        string $defaultView = 'table',
        string|null $template = null,
        array $criteria = [],
        array $sort = [],
        int $page = 1,
        int $perPage = 25,
    ): void {
        $this->index = $index;
        $this->resourceAlias = $resourceAlias;
        $this->section = $section;
        $this->routeNamePrefix = $routeNamePrefix;
        $this->vars = $vars;
        $this->title = $title;
        $this->routes = $routes;
        $this->view = $defaultView;
        $this->template = $template ?? 'crud/index.html.twig';
        $this->criteria = $criteria;
        $this->sort = $sort;
        $this->page = $page;
        $this->perPage = $perPage;
        $this->offset = max(0, ($this->page - 1) * $this->perPage);

        $this->resolveDisplayValues();
        $this->syncPaginationInputs();
        $this->updateSelectedCount();
    }

    public function getDefinition(): IndexDefinitionInterface
    {
        return $this->indexRegistry->get($this->index);
    }

    public function getState(): IndexState
    {
        return $this->stateNormalizer->normalize(
            new IndexState(
                criteria: $this->criteria,
                sort: $this->sort,
                page: $this->page,
                perPage: $this->perPage,
                view: $this->view,
                offset: $this->offset,
            ),
            $this->getDefinition(),
        );
    }

    /**
     * Reacts to the independent `IndexSearch` live component emitting its
     * `index_search:changed` event (`emitUp`) whenever the set of active
     * criteria changes (filter added/removed/cleared). The new criteria are
     * JSON-encoded by the emitter to keep the event payload a simple scalar.
     *
     * @param string $criteria JSON-encoded list of criteria
     */
    #[LiveListener('index_search:changed')]
    public function onSearchCriteriaChanged(#[LiveArg]
    string $criteria,): void
    {
        $decoded = json_decode($criteria, true);
        $this->criteria = is_array($decoded) ? array_values($decoded) : [];

        $this->resolveDisplayValues();
        $this->resetPage();
    }

    public function isSortable(string $field): bool
    {
        $sorts = $this->getDefinition()->getSorts();

        return isset($sorts[$field]);
    }

    public function getSortDirectionFor(string $field): string|null
    {
        if (! $this->isSortable($field)) {
            return null;
        }

        return $this->sort[$field] ?? null;
    }

    #[LiveAction]
    public function toggleSort(#[LiveArg]
    string $field,): void
    {
        if (! $this->isSortable($field)) {
            return;
        }

        $currentDirection = $this->getSortDirectionFor($field);

        if ($currentDirection === null) {
            $this->sort = [$field => 'asc'];
        } elseif ($currentDirection === 'asc') {
            $this->sort = [$field => 'desc'];
        } else {
            $this->sort = [];
        }

        $this->resetPage();
    }

    public function getResult(): IndexResult
    {
        return $this->dataProvider->provide(
            $this->getDefinition(),
            $this->getState(),
            [
                'resource_alias' => $this->resourceAlias,
                'section' => $this->section,
                'route_name_prefix' => $this->routeNamePrefix,
            ],
        );
    }

    public function getIndexView(): IndexViewInterface
    {
        $state = $this->getState();
        $result = $this->getResult();

        return $this->viewFactory->create(
            $this->getDefinition(),
            $state,
            $result,
        );
    }

    public function getTitleLabel(): string
    {
        return $this->title !== '' ? $this->title : 'wd.resource.unknown.plural';
    }

    public function hasCreateRoute(): bool
    {
        return $this->hasRouteName($this->routes['create'] ?? null);
    }

    public function getCreateRoute(): string|null
    {
        $routeName = $this->routes['create'] ?? null;

        if ($routeName === null || ! $this->hasRouteName($routeName)) {
            return null;
        }

        return $this->generateUrl($routeName);
    }

    /**
     * An item action is available at all (independently of the resource being
     * rendered) as soon as its underlying route is configured: the
     * per-resource authorization check happens later, in
     * `getItemActionsFor()`, exactly like `show`/`update`/`delete` used to
     * work before item actions became declarative.
     */
    public function hasItemActions(): bool
    {
        foreach ($this->getItemActionDefinitions() as $action) {
            if ($this->hasRoute($this->getItemActionRouteKey($action))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves, for the given resource, every item action declared on the
     * current table view that has a configured route the user is granted
     * access to (`{resourceAlias}.{action name}`), ready to be rendered.
     *
     * @return list<array{action: ActionDefinitionInterface, url: string}>
     */
    public function getItemActionsFor(object $resource): array
    {
        $result = [];

        foreach ($this->getItemActionDefinitions() as $action) {
            $url = $this->getItemActionUrlFor($action, $resource);
            if ($url === null) {
                continue;
            }

            $result[] = ['action' => $action, 'url' => $url];
        }

        return $result;
    }

    /**
     * The URL of the "primary" item action (declared via
     * `TableViewDefinition::$primaryItemAction`), used by the template to
     * make the whole row clickable, the same way `show` used to behave
     * implicitly.
     */
    public function getPrimaryItemActionUrlFor(object $resource): string|null
    {
        $primaryActionName = $this->getPrimaryItemAction();
        if ($primaryActionName === null) {
            return null;
        }

        foreach ($this->getItemActionDefinitions() as $action) {
            if ($action->getName() !== $primaryActionName) {
                continue;
            }

            return $this->getItemActionUrlFor($action, $resource);
        }

        return null;
    }

    public function getPrimaryItemAction(): string|null
    {
        return $this->getCurrentTableViewDefinition()?->getPrimaryItemAction();
    }

    private function getItemActionUrlFor(ActionDefinitionInterface $action, object $resource): string|null
    {
        if (! $this->isActionGranted($action->getName(), $resource)) {
            return null;
        }

        return $this->generateItemRoute($this->getItemActionRouteKey($action), $resource);
    }

    /**
     * The action's own `route` is the key into the `routes` map passed to
     * the component (e.g. `show`, `update`, `delete`, or any custom one),
     * falling back to the action `name` when they match (the common case).
     */
    private function getItemActionRouteKey(ActionDefinitionInterface $action): string
    {
        return $action->getRoute() ?? $action->getName();
    }

    /** @return list<ActionDefinitionInterface> */
    private function getItemActionDefinitions(): array
    {
        return $this->getCurrentTableViewDefinition()?->getItemActions() ?? [];
    }

    private function getCurrentTableViewDefinition(): TableViewDefinition|null
    {
        $definition = $this->getDefinition();

        if (! $definition->hasView($this->view)) {
            return null;
        }

        $view = $definition->getView($this->view);

        return $view instanceof TableViewDefinition ? $view : null;
    }

    public function getFirstItem(): int
    {
        $result = $this->getResult();

        if ($result->totalItems === 0) {
            return 0;
        }

        return $this->getState()->offset + 1;
    }

    public function getLastItem(): int
    {
        $result = $this->getResult();

        return min($this->getState()->offset + $result->perPage, $result->totalItems);
    }

    public function getLastPage(): int
    {
        $result = $this->getResult();

        return max(1, (int) ceil($result->totalItems / $result->perPage));
    }

    public function hasPreviousPage(): bool
    {
        return $this->getState()->offset > 0;
    }

    public function hasNextPage(): bool
    {
        return $this->getState()->page < $this->getLastPage();
    }

    #[LiveAction]
    public function nextPage(): void
    {
        if (! $this->hasNextPage()) {
            return;
        }

        $this->offset += $this->perPage;
        $this->page = intdiv($this->offset, $this->perPage) + 1;
        $this->syncPaginationInputs();
    }

    #[LiveAction]
    public function previousPage(): void
    {
        $this->offset = max(0, $this->offset - $this->perPage);
        $this->page = intdiv($this->offset, $this->perPage) + 1;
        $this->syncPaginationInputs();
    }

    #[LiveAction]
    public function resetPage(): void
    {
        $this->page = 1;
        $this->offset = 0;
        $this->syncPaginationInputs();
    }

    #[LiveAction]
    public function applyPagination(): void
    {
        $totalItems = $this->getResult()->totalItems;

        if ($totalItems === 0) {
            $this->page = 1;
            $this->perPage = max(1, $this->perPage);
            $this->offset = 0;
            $this->syncPaginationInputs();

            return;
        }

        $firstItem = max(1, min($this->firstItemInput, $totalItems));
        $lastItem = max($firstItem, min($this->lastItemInput, $totalItems));

        $this->perPage = max(1, $lastItem - $firstItem + 1);
        $this->offset = $firstItem - 1;
        $this->page = intdiv($this->offset, $this->perPage) + 1;

        $this->syncPaginationInputs();
    }

    public function onAllSelectedOnPageChanged(): void
    {
        foreach ($this->getCurrentPageIds() as $id) {
            if ($this->allSelectedOnPage) {
                $this->selectedIds[$id] = true;
            } else {
                unset($this->selectedIds[$id]);
            }
        }

        $this->updateSelectedCount();
    }

    public function updateSelectedCount(): void
    {
        $this->seedCurrentPageSelection();
        $this->selectedCount = count($this->getSelectedIdsList());
        $this->allSelectedOnPage = $this->isAllSelectedOnPage();
    }

    /**
     * Makes sure every id currently rendered on the page has an explicit
     * boolean entry in `selectedIds`, even when it is not selected.
     *
     * The frontend (Symfony UX LiveComponent) only allows writing to a
     * nested model path (`selectedIds.{id}`) if that path already exists in
     * the props initially sent to the browser: otherwise `ValueStore::has()`
     * returns false and the change is rejected client-side, so clicking an
     * unselected row checkbox would silently fail to trigger a request.
     */
    private function seedCurrentPageSelection(): void
    {
        foreach ($this->getCurrentPageIds() as $id) {
            if (array_key_exists($id, $this->selectedIds)) {
                continue;
            }

            $this->selectedIds[$id] = false;
        }
    }

    private function isAllSelectedOnPage(): bool
    {
        $currentPageIds = $this->getCurrentPageIds();

        if ($currentPageIds === []) {
            return false;
        }

        foreach ($currentPageIds as $id) {
            if (! $this->isIdSelected($id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Serializable context describing "on which records" a bulk action must be
     * executed, meant to be passed to the frontend/bulk action endpoint.
     *
     * When nothing has been explicitly selected, the default scope is "all":
     * every record matching the current criteria/filters, across all pages.
     *
     * @return array<string, mixed>
     */
    public function getBulkContext(): array
    {
        if ($this->selectedCount === 0) {
            return [
                'scope' => 'all',
                'ids' => [],
                'criteria' => $this->criteria,
                'count' => $this->getResult()->totalItems,
            ];
        }

        return [
            'scope' => 'manual',
            'ids' => $this->getSelectedIdsList(),
            'criteria' => $this->criteria,
            'count' => $this->selectedCount,
        ];
    }

    /** @return list<string> */
    private function getCurrentPageIds(): array
    {
        $ids = [];

        foreach ($this->getResult()->items as $item) {
            $id = '';
            if (is_object($item)) {
                $id = method_exists($item, 'getId') ? (string) $item->getId() : (string) ($item->id ?? '');
            }

            if ($id === '') {
                continue;
            }

            $ids[] = $id;
        }

        return $ids;
    }

    public function isIdSelected(string|int $id): bool
    {
        $selected = $this->selectedIds[(string) $id] ?? false;

        return $selected === true || $selected === 'true' || $selected === '1' || $selected === 1 || $selected === 'on';
    }

    /** @return list<string> */
    public function getSelectedIdsList(): array
    {
        $ids = [];
        foreach ($this->selectedIds as $id => $selected) {
            if ($this->isIdSelected($id)) {
                $ids[] = (string) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return list<ResourceActionDescriptor> */
    public function getBulkActions(): array
    {
        return $this->actionCollector->forResourceAlias(
            $this->resourceAlias,
            ResourceActionType::BULK,
        );
    }

    private function syncPaginationInputs(): void
    {
        $this->firstItemInput = $this->getFirstItem();
        $this->lastItemInput = $this->getLastItem();
    }

    private function hasRoute(string $action): bool
    {
        return $this->hasRouteName($this->routes[$action] ?? null);
    }

    private function hasRouteName(string|null $routeName): bool
    {
        if ($routeName === null || $routeName === '') {
            return false;
        }

        return $this->router->getRouteCollection()->get($routeName) !== null;
    }

    private function generateItemRoute(string $action, object $resource): string|null
    {
        $routeName = $this->routes[$action] ?? null;

        if ($routeName === null || ! $this->hasRouteName($routeName)) {
            return null;
        }

        $id = method_exists($resource, 'getId') ? (string) $resource->getId() : (string) ($resource->id ?? '');

        return $this->generateUrl($routeName, [
            'id' => $id,
        ]);
    }

    private function isActionGranted(string $action, object $resource): bool
    {
        return $this->isGranted($this->resourceAlias . '.' . $action, $resource);
    }

    private function resolveDisplayValues(): void
    {
        $definition = $this->getDefinition();
        $filters = $definition->getFilters();

        foreach ($this->criteria as $i => $criterion) {
            $field = $criterion['field'] ?? null;
            if (! isset($filters[$field])) {
                continue;
            }

            $filter = $filters[$field];
            $type = $filter->getType();

            if ($type !== 'entity' && $type !== 'choice') {
                continue;
            }

            // Se display_value è già un JSON con label, non facciamo nulla (probabilmente appena aggiunto)
            $displayValue = $criterion['display_value'] ?? null;
            if (is_string($displayValue) && str_starts_with($displayValue, '{') && str_contains($displayValue, '"label"')) {
                continue;
            }

            $value = $criterion['value'];
            $selected = is_array($value) ? $value : [$value];
            $selected = array_map(static fn ($v): string => (string) $v, $selected);

            $options = $this->filterOptionProvider->getOptions($definition, $field, '', $selected);
            if ($options === []) {
                continue;
            }

            if (is_array($value)) {
                $labels = [];
                $values = [];
                foreach ($options as $option) {
                    if (in_array((string) $option['value'], $selected, true)) {
                        $labels[] = $option['label'];
                        $values[] = $option['value'];
                    }
                }
                if ($labels !== []) {
                    $this->criteria[$i]['display_value'] = json_encode(['value' => $values, 'label' => $labels]);
                }
            } else {
                foreach ($options as $option) {
                    if ((string) $option['value'] === (string) $value) {
                        $this->criteria[$i]['display_value'] = json_encode(['value' => $option['value'], 'label' => $option['label']]);
                        break;
                    }
                }
            }
        }
    }
}
