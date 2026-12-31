<?php

namespace App\Mcp\Tools;

use App\Extensions\MenuItem;
use App\Extensions\NavigationRegistry;
use App\Mcp\Support\ContextResolver;
use App\Models\FiscalYear;
use App\Models\User;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Response;

/**
 * Text view of the application menu for the current user. It only reports access;
 * the routes and their middleware keep enforcing it.
 */
class FindMenuTool extends AccountingTool
{
    private const SUPER_ADMIN_PERMISSION = 'access-super-admin-panel';

    /** Permissions of buttons inside a page, which are not menu items of their own. */
    private const PAGE_ACTIONS = [
        'core.invoices.payments' => ['payments.change-status' => 'Change payment status'],
    ];

    protected string $name = 'find_menu';

    protected string $description = 'Find where a page is in the FreeAmir menu for the current user: menu path, absolute link, whether the user is allowed, and the readable name of the permission needed. Use it instead of guessing menus or links. Buttons inside a page are not menu items; see the guides for those.';

    public function shouldRegister(): bool
    {
        $context = ContextResolver::authContext();

        return $context !== null && (! $context->requiresApiAccess || $context->userCan('api.access'));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(120)->description('Optional word or phrase from a menu name, Persian or English. All menus are returned when omitted or when nothing matches.'),
            'language' => $schema->string()->enum(['fa', 'en'])->description('Use the language of the user’s question.'),
            'fiscal_year_id' => $schema->integer()->description('Optional authorized fiscal year ID.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'query' => ['sometimes', 'string', 'max:120'],
            'language' => ['sometimes', 'in:fa,en'],
            'fiscal_year_id' => ['sometimes', 'integer'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        if (isset($arguments['language'])) {
            app()->setLocale($arguments['language']);
        }

        $user = ContextResolver::authContext()->user;
        $context = ['user' => $user, 'fiscal_year_id' => (int) $fiscalYear->id];
        $entries = $this->entries(app(NavigationRegistry::class)->tree(), $user, $context);

        $query = trim($arguments['query'] ?? '');
        $matches = $query === '' ? [] : array_filter($entries, static function (array $entry) use ($query): bool {
            foreach (['fa', 'en'] as $locale) {
                $path = implode(' ', array_map(static fn (string $label): string => __($label, [], $locale), $entry['labels']));
                if (mb_stripos($path, $query) !== false) {
                    return true;
                }
            }

            return false;
        });

        return $this->success([
            'menus' => array_map($this->present(...), array_values($matches ?: $entries)),
            'how_to_get_access' => $this->howToGetAccess($user, $entries),
        ]);
    }

    /**
     * @param  array<int, array{item: MenuItem, children: array}>  $tree
     * @param  array<int, string>  $labels
     * @return array<int, array<string, mixed>>
     */
    private function entries(array $tree, User $user, array $context, array $labels = [], ?array $blocked = null): array
    {
        $entries = [];

        foreach ($tree as $node) {
            $item = $node['item'];
            if ($item->label === null || ($item->route !== null && ! Route::has($item->route))) {
                continue;
            }
            if ($item->visible !== null && ! ($item->visible instanceof Closure && ($item->visible)($context))) {
                continue;
            }
            if ($this->isHiddenSuperAdminItem($item, $user)) {
                continue;
            }

            $path = [...$labels, $item->label];
            // A page's own requirement is more precise than that of the group hiding it.
            $requirement = $this->missingRequirement($item, $user) ?? $blocked;

            if ($item->route !== null) {
                $entries[] = [
                    'item' => $item,
                    'labels' => $path,
                    'missing' => $requirement,
                    'user' => $user,
                ];
            }

            $entries = [...$entries, ...$this->entries($node['children'], $user, $context, $path, $requirement)];
        }

        return $entries;
    }

    private function isHiddenSuperAdminItem(MenuItem $item, User $user): bool
    {
        if ($user->can(self::SUPER_ADMIN_PERMISSION)) {
            return false;
        }

        if (in_array(self::SUPER_ADMIN_PERMISSION, $item->permissions, true)) {
            return true;
        }

        foreach ($this->middleware($item) as $middleware) {
            if (! str_starts_with($middleware, 'permission:')) {
                continue;
            }

            $permissions = explode('|', substr($middleware, strlen('permission:')));
            if (in_array(self::SUPER_ADMIN_PERMISSION, $permissions, true)
                && ! collect($permissions)->contains(fn (string $permission): bool => $user->can($permission))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    private function middleware(MenuItem $item): array
    {
        if ($item->route === null) {
            return [];
        }

        return array_filter(Route::getRoutes()->getByName($item->route)?->gatherMiddleware() ?? [], 'is_string');
    }

    /**
     * Same guards as the sidebar menu and the route middleware.
     *
     * @return array{type: string, label: string}|null
     */
    private function missingRequirement(MenuItem $item, User $user): ?array
    {
        $permission = ['type' => 'permission', 'label' => $item->label];

        if ($item->permissions !== []) {
            $results = array_map(static fn (string $name): bool => $user->can($name), $item->permissions);
            if ($item->permissionMode === 'all' ? in_array(false, $results, true) : ! in_array(true, $results, true)) {
                return $permission;
            }
        }

        $middleware = $this->middleware($item);
        if (in_array('check-permission', $middleware, true) && ! $this->canRoute($user, $item->route)) {
            return $permission;
        }

        if (in_array('ensure-employee', $middleware, true)) {
            if (! $user->can('employee-portal.dashboard')) {
                return $permission;
            }
            if (! $user->employee()->exists()) {
                return ['type' => 'employee', 'label' => $item->label];
            }
        }

        return null;
    }

    private function canRoute(User $user, string $route): bool
    {
        $wildcard = str_contains($route, '.') ? preg_replace('/\.[^.]+$/', '.*', $route) : "{$route}.*";

        return $user->can($route) || $user->can($wildcard);
    }

    /** @param array<string, mixed> $entry */
    private function present(array $entry): array
    {
        /** @var MenuItem $item */
        $item = $entry['item'];
        $missing = $entry['missing'];

        $result = [
            'menu' => $this->path($entry['labels']),
            'allowed' => $missing === null,
        ];

        if ($missing === null) {
            $result['url'] = route($item->route, $item->routeParameters);
        } else {
            $result['required_permission'] = $missing['type'] === 'employee'
                ? __('An employee record linked to your account')
                : __('Access to :page', ['page' => __($missing['label'])]);
        }

        foreach (self::PAGE_ACTIONS[$item->id] ?? [] as $permission => $label) {
            $result['page_actions'][] = [
                'action' => __($label),
                'allowed' => $missing === null && $this->canRoute($entry['user'], $permission),
                'required_permission' => __($label),
            ];
        }

        return $result;
    }

    /** @param array<int, string> $labels */
    private function path(array $labels): string
    {
        return implode(app()->isLocale('fa') ? ' ← ' : ' → ', array_map(static fn (string $label): string => __($label), $labels));
    }

    /** @param array<int, array<string, mixed>> $entries */
    private function howToGetAccess(User $user, array $entries): string
    {
        $managesRoles = $user->can(self::SUPER_ADMIN_PERMISSION) && $this->canRoute($user, 'roles.index');
        if ($managesRoles && Route::has('roles.index')) {
            return __('Add the permission to one of your roles on the Roles page: :url', ['url' => route('roles.index')]);
        }

        $usersMenu = $this->path(['Management', 'System', 'Users']);
        if ($this->canRoute($user, 'users.edit')) {
            return __('Grant a role with this permission to the user from :menu: :url', ['menu' => $usersMenu, 'url' => route('users.index')]);
        }

        return __('Ask your company manager to grant it from :menu.', ['menu' => $usersMenu]);
    }
}
