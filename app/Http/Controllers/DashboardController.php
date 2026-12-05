<?php
namespace App\Http\Controllers;
use App\Models\{Contract, ContractTask, Hotel, Platform, Season};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\SimpleXlsx;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        if (auth()->user()->role === 'CONTRACTING') {
            return redirect()->route('contracting.index');
        }
        if (auth()->user()->role === 'ENTRY_MANAGER') {
            return $this->myTasks($request);
        }
        $contracts = Contract::with(['hotel','season','tasks.platform','tasks.assignee','tasks.completer','tasks.noteAuthor'])
            ->where('purchase_contract_received', true)
            ->whereHas('season', fn ($season) => $season->current())
            ->whereHas('tasks', fn ($task) => $task->where('is_active', true))
            ->latest('updated_at')
            ->get();
        $seasons = Season::where('active', true)->whereNull('hotel_id')->orderBy('start_date')->get();
        $tasks = ContractTask::where('is_active', true)->whereHas('contract', fn ($contract) => $contract
            ->where('purchase_contract_received', true)
            ->whereHas('season', fn ($season) => $season->current()));
        $totalTasks = (clone $tasks)->count();
        $completed = (clone $tasks)->where('status', 'COMPLETED')->count();
        $platforms = Platform::where('active', true)
            ->orderByRaw("CASE platform_group WHEN 'SEJOUR' THEN 1 WHEN 'PLATFORM' THEN 2 ELSE 3 END")
            ->orderByRaw("CASE WHEN platform_group = 'SEJOUR' THEN CASE label WHEN 'DNA' THEN 1 WHEN 'JMT' THEN 2 WHEN 'PEAK' THEN 3 WHEN 'SUN' THEN 4 WHEN 'SUNQUEST' THEN 5 WHEN 'HEY TRIP' THEN 6 WHEN 'AURUM' THEN 7 WHEN 'PAXIMUM' THEN 8 ELSE 99 END WHEN platform_group = 'PLATFORM' THEN CASE label WHEN 'DNA' THEN 1 WHEN 'PEAK' THEN 2 WHEN 'SUN' THEN 3 WHEN 'SUNQUEST' THEN 4 WHEN 'JMT' THEN 5 WHEN 'BBX ONLINE' THEN 6 WHEN 'HEY TRIP' THEN 7 ELSE 99 END ELSE 99 END")
            ->get()
            ->map(function ($platform) {
            $query = ContractTask::where('platform_id', $platform->id)->where('is_active', true)
                ->whereHas('contract', fn ($contract) => $contract
                    ->where('purchase_contract_received', true)
                    ->whereHas('season', fn ($season) => $season->current()));
            $total = (clone $query)->count();
            $done = (clone $query)->where('status', 'COMPLETED')->count();
            $byType = collect([
                ['label' => 'Winter', 'types' => ['WINTER', 'YEAR']],
                ['label' => 'Summer', 'types' => ['SUMMER', 'YEAR']],
            ])->map(function ($type) use ($platform) {
                $query = ContractTask::where('platform_id', $platform->id)->where('is_active', true)
                    ->whereHas('contract', fn ($contract) => $contract->where('purchase_contract_received', true)
                        ->whereHas('season', fn ($season) => $season->current()->whereIn('contract_type', $type['types'])));
                $typeTotal = (clone $query)->count();
                $typeDone = (clone $query)->where('status', 'COMPLETED')->count();
                return (object)['label' => $type['label'], 'total' => $typeTotal, 'done' => $typeDone, 'percent' => $typeTotal ? round($typeDone * 100 / $typeTotal) : 0];
            });
            return (object)['id'=>$platform->id,'name'=>$platform->name,'label'=>$platform->label ?? $platform->name,'group'=>$platform->platform_group ?? 'OTHER','total'=>$total,'done'=>$done,'pending'=>$total-$done,'percent'=>$total ? round($done*100/$total) : 0, 'byType' => $byType];
        });
        // La matrice est volontairement construite Hôtel × Saison : chaque cellule
        // avance uniquement à partir des tâches cochées pour ce contrat précis.
        $hotelsBySeason = $contracts->groupBy('hotel_id');
        $sejourBundleLabels = ['DNA', 'JMT', 'PEAK', 'SUN', 'SUNQUEST'];
        $sejourBundlePlatformIds = $platforms
            ->where('group', 'SEJOUR')
            ->whereIn('label', $sejourBundleLabels)
            ->pluck('id');

        // Count completed contracts in the Sejour bundle, not the five TO tasks.
        $sejourBundleProgress = collect([
            ['label' => 'Winter', 'types' => ['WINTER', 'YEAR']],
            ['label' => 'Summer', 'types' => ['SUMMER', 'YEAR']],
        ])->map(function ($definition) use ($contracts, $sejourBundlePlatformIds) {
            $typeContracts = $contracts->filter(fn ($contract) => in_array($contract->season->contract_type, $definition['types']));
            $total = $typeContracts->count();
            $done = $typeContracts->filter(function ($contract) use ($sejourBundlePlatformIds) {
                $bundleTasks = $contract->tasks
                    ->where('is_active', true)
                    ->whereIn('platform_id', $sejourBundlePlatformIds);

                return $bundleTasks->count() === $sejourBundlePlatformIds->count()
                    && $bundleTasks->every(fn ($task) => $task->status === 'COMPLETED');
            })->count();

            return (object) [
                'label' => $definition['label'],
                'total' => $total,
                'done' => $done,
                'percent' => $total ? round($done * 100 / $total) : 0,
            ];
        });

        return view('dashboard', compact('contracts','platforms','totalTasks','completed','seasons','hotelsBySeason','sejourBundleProgress'));
    }

    public function myTasks(Request $request)
    {
        $platforms = Platform::where('active', true)
            ->orderByRaw("CASE platform_group WHEN 'SEJOUR' THEN 1 WHEN 'PLATFORM' THEN 2 ELSE 3 END")
            ->orderByRaw("CASE WHEN platform_group = 'SEJOUR' THEN CASE label WHEN 'DNA' THEN 1 WHEN 'JMT' THEN 2 WHEN 'PEAK' THEN 3 WHEN 'SUN' THEN 4 WHEN 'SUNQUEST' THEN 5 WHEN 'HEY TRIP' THEN 6 WHEN 'AURUM' THEN 7 WHEN 'PAXIMUM' THEN 8 ELSE 99 END WHEN platform_group = 'PLATFORM' THEN CASE label WHEN 'DNA' THEN 1 WHEN 'PEAK' THEN 2 WHEN 'SUN' THEN 3 WHEN 'SUNQUEST' THEN 4 WHEN 'JMT' THEN 5 WHEN 'BBX ONLINE' THEN 6 WHEN 'HEY TRIP' THEN 7 ELSE 99 END ELSE 99 END")
            ->get();
        $allowedPlatformIds = auth()->user()->platforms()->pluck('platforms.id')->all();
        $allowedPlatformGroups = $platforms->whereIn('id', $allowedPlatformIds)->pluck('platform_group');
        $requestedPlatformGroup = strtoupper((string) $request->input('platform_group'));
        // Any agent can open both tabs. A tab without access is read-only:
        // it shows every TO of that group, and checkboxes stay locked.
        $defaultPlatformGroup = in_array($requestedPlatformGroup, ['SEJOUR', 'PLATFORM'], true)
                ? $requestedPlatformGroup
                : ($allowedPlatformGroups->contains('SEJOUR') ? 'SEJOUR' : 'PLATFORM');
        $readOnlyGroup = ! $allowedPlatformGroups->contains($defaultPlatformGroup);
        $visiblePlatformIds = $readOnlyGroup
            ? $platforms->where('platform_group', $defaultPlatformGroup)->pluck('id')->all()
            : $allowedPlatformIds;
        $taskStatus = strtoupper((string) $request->input('task_status'));
        $taskStatus = in_array($taskStatus, ['PENDING', 'COMPLETED'], true) ? $taskStatus : null;
        $selectedPlatformId = (int) $request->input('platform_id');
        $selectedPlatform = $platforms
            ->whereIn('id', $visiblePlatformIds)
            ->where('platform_group', $defaultPlatformGroup)
            ->firstWhere('id', $selectedPlatformId);
        $selectedPlatformId = $selectedPlatform?->id;

        // Use the same active-period rule as Contract receipt follow-up.
        $contracts = Contract::with(['hotel', 'season', 'tasks.platform', 'tasks.completer', 'tasks.noteAuthor'])
            ->where('purchase_contract_received', true)
            ->whereHas('season', fn ($season) => $season->current())
            ->whereHas('tasks', function ($task) use ($taskStatus, $selectedPlatformId, $defaultPlatformGroup, $visiblePlatformIds) {
                $task->where('is_active', true)->whereIn('platform_id', $visiblePlatformIds)
                    ->whereHas('platform', fn ($platform) => $platform->where('platform_group', $defaultPlatformGroup)->orWhereNull('platform_group'))
                    ->when($taskStatus, fn ($query) => $query->where('status', $taskStatus))
                    ->when($selectedPlatformId, fn ($query) => $query->where('platform_id', $selectedPlatformId));
            })
            ->orderBy('season_id')->orderBy('hotel_id')->get();
        $sejourBundleLabels = ['DNA', 'JMT', 'PEAK', 'SUN', 'SUNQUEST'];
        $sejourBundlePlatformIds = $platforms
            ->where('platform_group', 'SEJOUR')
            ->filter(fn ($platform) => in_array($platform->label ?? $platform->name, $sejourBundleLabels, true))
            ->pluck('id');

        // Progress is per TO (all received contracts of that TO), not per assignee,
        // so two agents sharing a TO see the same figures.
        $toProgress = $platforms->whereIn('id', $visiblePlatformIds)->map(function ($platform) {
            $tasks = ContractTask::where('platform_id', $platform->id)->where('is_active', true)
                ->whereHas('contract', fn ($contract) => $contract
                    ->where('purchase_contract_received', true)
                    ->whereHas('season', fn ($season) => $season->current()));
            $winterTasks = (clone $tasks)->whereHas('contract.season', fn ($season) => $season->whereIn('contract_type', ['WINTER', 'YEAR']));
            $summerTasks = (clone $tasks)->whereHas('contract.season', fn ($season) => $season->whereIn('contract_type', ['SUMMER', 'YEAR']));

            return (object) [
                'label' => $platform->label ?? $platform->name,
                'group' => $platform->platform_group ?? 'OTHER',
                'bundle' => false,
                'winterReceived' => (clone $winterTasks)->count(),
                'winterEntered' => (clone $winterTasks)->where('status', 'COMPLETED')->count(),
                'summerReceived' => (clone $summerTasks)->count(),
                'summerEntered' => (clone $summerTasks)->where('status', 'COMPLETED')->count(),
            ];
        });

        // DNA, JMT, PEAK, SUN and SUNQUEST are one shared Sejour entry.
        // Display and count them as one contract, not five separate TO tasks.
        $sejourBundleProgress = collect([
            ['types' => ['WINTER', 'YEAR'], 'received' => 'winterReceived', 'entered' => 'winterEntered'],
            ['types' => ['SUMMER', 'YEAR'], 'received' => 'summerReceived', 'entered' => 'summerEntered'],
        ])->reduce(function ($progress, $definition) use ($contracts, $sejourBundlePlatformIds, $visiblePlatformIds) {
            $bundleContracts = $contracts
                ->filter(fn ($contract) => in_array($contract->season->contract_type, $definition['types'], true))
                ->filter(fn ($contract) => $contract->tasks->where('is_active', true)
                    ->whereIn('platform_id', $sejourBundlePlatformIds)
                    ->contains(fn ($task) => in_array($task->platform_id, $visiblePlatformIds)));

            $progress->{$definition['received']} = $bundleContracts->count();
            $progress->{$definition['entered']} = $bundleContracts->filter(function ($contract) use ($sejourBundlePlatformIds) {
                $bundleTasks = $contract->tasks->where('is_active', true)->whereIn('platform_id', $sejourBundlePlatformIds);

                return $bundleTasks->count() === $sejourBundlePlatformIds->count()
                    && $bundleTasks->every(fn ($task) => $task->status === 'COMPLETED');
            })->count();

            return $progress;
        }, (object) [
            'label' => 'Sejour: DNA / JMT / PEAK / SUN / SQ',
            'group' => 'SEJOUR',
            'bundle' => true,
            'winterReceived' => 0,
            'winterEntered' => 0,
            'summerReceived' => 0,
            'summerEntered' => 0,
        ]);

        $toProgress = collect([$sejourBundleProgress])->concat(
            $toProgress->reject(fn ($progress) => $progress->group === 'SEJOUR'
                && in_array($progress->label, $sejourBundleLabels, true))
        )->values();
        $hotels = Hotel::where('active', true)->orderBy('name')->get();
        $seasons = Season::where('active', true)->whereNull('hotel_id')->orderBy('start_date')->get();
        // Winter 2026/2027 and Summer 2027 belong to one campaign (2027).
        // The next campaign groups Winter 2027/2028 with Summer 2028.
        $seasonGroups = $contracts->groupBy(function ($contract) {
            preg_match_all('/\d{4}/', $contract->season->name, $years);
            return (int) (end($years[0]) ?: $contract->season->end_date->year);
        })->sortKeys();
        $filterPlatforms = $platforms->whereIn('id', $visiblePlatformIds)->where('platform_group', $defaultPlatformGroup);
        return view('tasks.index', compact('contracts', 'platforms', 'allowedPlatformIds', 'hotels', 'seasons', 'seasonGroups', 'defaultPlatformGroup', 'toProgress', 'taskStatus', 'selectedPlatformId', 'filterPlatforms', 'readOnlyGroup'));
    }

    public function exportMyTasks(Request $request)
    {
        abort_unless(auth()->user()->role === 'ENTRY_MANAGER', 403);
        $taskStatus = strtoupper((string) $request->input('task_status'));
        $taskStatus = in_array($taskStatus, ['PENDING', 'COMPLETED'], true) ? $taskStatus : null;
        $selectedPlatformId = (int) $request->input('platform_id');
        $platformGroup = strtoupper((string) $request->input('platform_group'));
        $platformGroup = in_array($platformGroup, ['SEJOUR', 'PLATFORM'], true) ? $platformGroup : null;

        $tasks = ContractTask::with(['contract.hotel', 'contract.season', 'platform'])
            ->whereIn('platform_id', auth()->user()->platforms()->pluck('platforms.id'))
            ->where('is_active', true)
            ->when($taskStatus, fn ($query) => $query->where('status', $taskStatus))
            ->when($selectedPlatformId, fn ($query) => $query->where('platform_id', $selectedPlatformId))
            ->when($platformGroup, fn ($query) => $query->whereHas('platform', fn ($platform) => $platform->where('platform_group', $platformGroup)))
            ->whereHas('contract', fn ($contract) => $contract->where('purchase_contract_received', true)
                ->whereHas('season', fn ($season) => $season->current())
                ->when($request->filled('hotel'), fn ($query) => $query->whereHas('hotel', fn ($hotel) => $hotel->whereRaw('LOWER(name) LIKE ?', ['%'.strtolower($request->hotel).'%']))))
            ->orderBy('platform_id')->orderBy('contract_id')->get();
        $rows = $tasks->map(fn ($task) => [$task->contract->hotel->name, ucfirst(strtolower($task->contract->season->contract_type)), $task->contract->season->start_date->format('d/m/Y'), $task->contract->season->end_date->format('d/m/Y'), $task->platform->label ?? $task->platform->name, ucfirst(strtolower($task->status)), $task->completed_at?->format('d/m/Y H:i') ?? '']);

        return SimpleXlsx::download('my-task-status-'.now()->format('Y-m-d').'.xlsx', ['Hotel', 'Contract type', 'Start date', 'End date', 'TO', 'Entry status', 'Completed at'], $rows);
    }

    public function history()
    {
        $platforms = Platform::where('active', true)->orderBy('name')->get();
        $contracts = Contract::with(['hotel', 'season', 'tasks.platform'])
            ->whereHas('season', fn ($query) => $query->whereDate('end_date', '<', today()))
            ->orderByDesc('season_id')->orderBy('hotel_id')->get();
        return view('tasks.history', compact('contracts', 'platforms'));
    }
}
