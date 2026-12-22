<?php

namespace Modules\Expenses\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Modules\Accounting\Support\JournalReferenceRegistry;
use Modules\Accounting\Support\JournalReferenceType;
use Modules\Core\Dashboards\Dashboard;
use Modules\Core\Dashboards\DashboardRegistry;
use Modules\Core\Notifications\ChangeNotificationRegistry;
use Modules\Core\Notifications\WatchedEntity;
use Modules\Expenses\Dashboards\ExpensesSection;
use Modules\Expenses\Http\Controllers\ExpenseController;
use Modules\Expenses\Http\Resources\ExpenseResource;
use Modules\Expenses\Models\Expense;
use Modules\Expenses\Models\ExpenseCategory;
use Modules\Expenses\Policies\ExpenseCategoryPolicy;
use Modules\Expenses\Policies\ExpensePolicy;
use Nwidart\Modules\Support\ModuleServiceProvider;

class ExpensesServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Expenses';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'expenses';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    // protected array $commands = [];

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * Define module schedules.
     *
     * @param  $schedule
     */
    // protected function configureSchedules(Schedule $schedule): void
    // {
    //     $schedule->command('inspire')->hourly();
    // }

    /**
     * The expenses a journal entry can come from, shown in full on the entry. An expense has no number of its own; its reference stands for one.
     */
    private function registerJournalReferences(JournalReferenceRegistry $registry): void
    {
        $registry->register(new JournalReferenceType('expense', 'accounting.journal_types.expense', Expense::class, ExpenseResource::class, 'expenses.view', ExpenseController::RELATIONS, fn (Expense $expense): ?string => $expense->reference));
    }

    public function boot(): void
    {
        parent::boot();

        Gate::policy(ExpenseCategory::class, ExpenseCategoryPolicy::class);
        Gate::policy(Expense::class, ExpensePolicy::class);
        $this->registerJournalReferences(app(JournalReferenceRegistry::class));

        app(ChangeNotificationRegistry::class)->watch(new WatchedEntity(
            module: 'expenses', entity: 'Expense', label: 'expense', path: 'expenses', permission: 'expenses.view',
            model: Expense::class, nameAttribute: 'reference', ownerColumns: ['created_by'],
        ));

        $dashboards = app(DashboardRegistry::class);
        $dashboards->register(new Dashboard('expenses', 'Expenses', 'expenses-dashboard.view', 'What was spent, on what, and what waits for approval.'));
        $dashboards->section('expenses', app(ExpensesSection::class));
    }
}
