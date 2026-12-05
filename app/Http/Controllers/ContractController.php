<?php
namespace App\Http\Controllers;
use App\Models\{ActivityLog, Contract, ContractTask, Hotel, Platform, Season};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ContractController extends Controller
{
    public function create(){ return view('contracts.create',['hotels'=>Hotel::where('active',true)->orderBy('name')->get(),'seasons'=>Season::where('active', true)->whereNull('hotel_id')->orderBy('start_date')->get()]); }
    public function store(Request $request){
        $data=$request->validate(['hotel_id'=>'nullable|exists:hotels,id','hotel_name'=>'nullable|string|max:120|required_without:hotel_id','destination'=>'nullable|string|max:120','season_names'=>'required|array|min:1','season_names.*'=>'required|string|max:100','received_date'=>'required|date','start_date'=>'nullable|date','end_date'=>'nullable|date','notes'=>'nullable|string']);
        $contract=DB::transaction(function() use($data){
            if (empty($data['hotel_id'])) {
                $hotel = Hotel::firstOrCreate(['name' => $data['hotel_name']], ['destination' => $data['destination'] ?? null]);
                $data['hotel_id'] = $hotel->id;
            }
            foreach ($data['season_names'] as $seasonName) {
                preg_match_all('/\d{4}/', $seasonName, $years);
                $seasonEndYear = (int) (end($years[0]) ?: now()->year);
                $season = Season::firstOrCreate(
                    ['name' => trim($seasonName)],
                    ['code' => Str::upper(Str::slug($seasonName)), 'start_date' => now()->setYear($seasonEndYear)->startOfYear(), 'end_date' => now()->setYear($seasonEndYear)->endOfYear(), 'active' => true]
                );
                $contract = Contract::firstOrCreate(
                    ['hotel_id' => $data['hotel_id'], 'season_id' => $season->id],
                    ['received_date' => $data['received_date'], 'purchase_contract_received' => true, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id()]
                );
                foreach(Platform::where('active', true)->get() as $platform){
                    $owner=$platform->users()->where('active',true)->first();
                    ContractTask::firstOrCreate(['contract_id'=>$contract->id,'platform_id'=>$platform->id], ['assigned_user_id'=>$owner?->id]);
                }
                ActivityLog::create(['user_id'=>auth()->id(),'contract_id'=>$contract->id,'action'=>'CONTRACT_CREATED','details'=>'Contract and platform tasks created automatically']);
            }
            return $contract;
        });
        return redirect()->route('tasks.index')->with('success','Hotel added. Tasks are now available for assigned platforms.');
    }
    public function updateTask(Request $request, ContractTask $task){
        // Tout agent ayant accès au TO peut saisir ; completed_by garde la traçabilité.
        abort_unless($task->is_active && auth()->user()->platforms()->where('platforms.id', $task->platform_id)->exists(), 403);
        $status=$request->validate(['status'=>'required|in:PENDING,IN_PROGRESS,COMPLETED,BLOCKED'])['status'];
        $task->update(['status'=>$status,'completed_at'=>$status==='COMPLETED'?now():null,'completed_by'=>$status==='COMPLETED'?auth()->id():null]);
        ActivityLog::create(['user_id'=>auth()->id(),'contract_id'=>$task->contract_id,'platform_id'=>$task->platform_id,'action'=>'STATUT_MODIFIE','details'=>"Statut défini sur {$status}"]);
        return $this->redirectToTasks($request)->with('success','Statut mis à jour.');
    }

    /**
     * The five core Sejour TOs are entered together operationally.
     */
    public function updateSejourBundle(Request $request, ContractTask $task)
    {
        $bundleLabels = ['DNA', 'JMT', 'PEAK', 'SUN', 'SUNQUEST'];
        $contract = $task->contract;
        $allowedPlatformIds = auth()->user()->platforms()->pluck('platforms.id');

        abort_unless(
            $task->is_active
            && $allowedPlatformIds->contains($task->platform_id)
            && $task->platform->platform_group === 'SEJOUR'
            && in_array($task->platform->label, $bundleLabels),
            403
        );

        $tasks = ContractTask::query()
            ->where('contract_id', $contract->id)
            ->where('is_active', true)
            ->whereIn('platform_id', $allowedPlatformIds)
            ->whereHas('platform', fn ($platform) => $platform
                ->where('platform_group', 'SEJOUR')
                ->whereIn('label', $bundleLabels))
            ->get();

        // An agent can update the bundle only with access to all five TOs.
        abort_unless($tasks->count() === count($bundleLabels), 403);

        $markCompleted = $tasks->contains(fn ($task) => $task->status !== 'COMPLETED');

        DB::transaction(function () use ($tasks, $contract, $markCompleted) {
            $tasks->each(function ($task) use ($markCompleted) {
                $task->update([
                    'status' => $markCompleted ? 'COMPLETED' : 'PENDING',
                    'completed_at' => $markCompleted ? now() : null,
                    'completed_by' => $markCompleted ? auth()->id() : null,
                ]);
            });

            ActivityLog::create([
                'user_id' => auth()->id(),
                'contract_id' => $contract->id,
                'action' => 'SEJOUR_BUNDLE_STATUS_MODIFIE',
                'details' => 'DNA, JMT, PEAK, SUN and SUNQUEST updated together',
            ]);
        });

        return $this->redirectToTasks($request)->with('success', 'The Sejour bundle was updated.');
    }

    /**
     * Agent note on one contract for one TO (e.g. "contract not created on the
     * platform yet"). For the Sejour bundle the note is saved on its five TOs.
     */
    public function updateTaskNote(Request $request, ContractTask $task)
    {
        $allowedPlatformIds = auth()->user()->platforms()->pluck('platforms.id');
        abort_unless($task->is_active && $allowedPlatformIds->contains($task->platform_id), 403);

        $note = trim((string) $request->validate(['agent_note' => 'nullable|string|max:500'])['agent_note']) ?: null;
        $bundleLabels = ['DNA', 'JMT', 'PEAK', 'SUN', 'SUNQUEST'];
        $tasks = $request->boolean('sejour_bundle') && $task->platform->platform_group === 'SEJOUR'
            ? ContractTask::where('contract_id', $task->contract_id)->where('is_active', true)
                ->whereIn('platform_id', $allowedPlatformIds)
                ->whereHas('platform', fn ($platform) => $platform->where('platform_group', 'SEJOUR')->whereIn('label', $bundleLabels))
                ->get()
            : collect([$task]);

        $tasks->each(fn ($item) => $item->update([
            'agent_note' => $note,
            'agent_note_by' => $note ? auth()->id() : null,
            'agent_note_at' => $note ? now() : null,
        ]));

        ActivityLog::create([
            'user_id' => auth()->id(),
            'contract_id' => $task->contract_id,
            'platform_id' => $task->platform_id,
            'action' => $note ? 'AGENT_NOTE_SAVED' : 'AGENT_NOTE_REMOVED',
            'details' => $note ?? '',
        ]);

        return $this->redirectToTasks($request)->with('success', $note ? 'Note saved.' : 'Note removed.');
    }

    private function redirectToTasks(Request $request)
    {
        $query = [];
        $platformGroup = strtoupper((string) $request->input('platform_group'));

        if (in_array($platformGroup, ['SEJOUR', 'PLATFORM'], true)) {
            $query['platform_group'] = $platformGroup;
        }

        $taskStatus = strtoupper((string) $request->input('task_status'));
        if (in_array($taskStatus, ['PENDING', 'COMPLETED'], true)) {
            $query['task_status'] = $taskStatus;
        }

        if ($request->filled('platform_id')) {
            $query['platform_id'] = (int) $request->input('platform_id');
        }

        return redirect()->route('tasks.index', $query);
    }

    public function destroy(Contract $contract)
    {
        $hotelName = $contract->hotel->name;
        $season = $contract->season;
        $contract->delete();
        // If this was the final contract for the season, remove the season too.
        // It will consequently disappear from every dashboard progress indicator.
        if ($season->contracts()->doesntExist()) {
            $season->delete();
        }
        return back()->with('success', "{$hotelName} contract deleted.");
    }
}
