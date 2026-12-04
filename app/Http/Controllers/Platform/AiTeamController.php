<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Jobs\RunPlatformAiDiscussion;
use App\Models\PlatformActivityLog;
use App\Models\PlatformAiAgent;
use App\Models\PlatformAiDiscussion;
use App\Models\PlatformAiMemory;
use App\Models\PlatformAiMessage;
use App\Models\PlatformAiOwnerContext;
use App\Models\PlatformAiRecord;
use App\Models\PlatformAiTask;
use App\Models\PlatformAiTelegramBot;
use App\Models\PlatformAiTelegramGroup;
use App\Models\PlatformAiTelegramIdentity;
use App\Models\PlatformAiTelegramMessage;
use App\Models\PlatformAiTelegramUpdate;
use App\Models\PlatformAiWhatsAppMessage;
use App\Models\SeoArticle;
use App\Services\PlatformAiAttachmentService;
use App\Services\PlatformAiContext;
use App\Services\PlatformAiOperations;
use App\Services\PlatformAgents\Seo\WatikWriter;
use App\Services\PlatformTelegramBotRegistry;
use App\Services\PlatformWhatsApp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AiTeamController extends Controller
{
    public function index(PlatformAiOperations $operations)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $operations->ensureAgents();
        app(PlatformTelegramBotRegistry::class)->sync();
        $agents = PlatformAiAgent::withCount(['tasks as open_tasks_count' => fn ($q) => $q->whereIn('status', ['proposed', 'approved'])])->orderBy('id')->get();
        $activeTasks = PlatformAiTask::query()->where(fn ($query) => $query
            ->whereNull('payload->archived')->orWhere('payload->archived', false));
        $taskMetrics = [
            'total' => (clone $activeTasks)->count(),
            'proposed' => (clone $activeTasks)->where('status', 'proposed')->count(),
            'approved' => (clone $activeTasks)->where('status', 'approved')->count(),
            'rejected' => (clone $activeTasks)->where('status', 'rejected')->count(),
            'approval' => (clone $activeTasks)->where('requires_approval', true)->whereNull('approved_at')->count(),
        ];
        $tasks = (clone $activeTasks)->with(['agent', 'delegatedByAgent', 'executions' => fn ($query) => $query->latest()])
            ->latest()->orderByDesc('id')->limit(100)->get();
        $linkedTaskId = request()->integer('task');
        if ($linkedTaskId && ! $tasks->contains('id', $linkedTaskId)) {
            $linkedTask = (clone $activeTasks)->with(['agent', 'delegatedByAgent', 'executions' => fn ($query) => $query->latest()])
                ->find($linkedTaskId);
            if ($linkedTask) {
                $tasks->push($linkedTask);
            }
        }
        $taskDatasetIsLimited = $taskMetrics['total'] > 100;
        $draftArticles = SeoArticle::whereIn('id', $tasks->pluck('result')->map(fn ($result) => data_get($result, 'draft_article_id'))->filter())
            ->get()->keyBy('id');
        $taskActivities = PlatformActivityLog::with('admin:id,name')
            ->where('subject_type', PlatformAiTask::class)
            ->whereIn('subject_id', $tasks->pluck('id'))
            ->latest()->get()->groupBy('subject_id');
        $records = PlatformAiRecord::latest()->limit(30)->get();
        $counts = PlatformAiRecord::selectRaw('kind, count(*) total')->groupBy('kind')->pluck('total', 'kind');
        $connections = [
            ['Instagram & Meta Ads', filled(config('services.meta_marketing.access_token')) && filled(config('services.meta_marketing.ad_account_id'))],
            ['TikTok & TikTok Ads', filled(config('services.tiktok_marketing.access_token')) && filled(config('services.tiktok_marketing.advertiser_id'))],
            ['WhatsApp Business', filled(config('services.whatsapp_business.access_token')) && filled(config('services.whatsapp_business.phone_number_id'))],
            ['Yoka AI', filled(config('services.yoka_ai.key'))],
            ['Payment & subscription Yoka', true],
            ['Database tenant Yoka', true],
        ];
        $profiles = PlatformAiOperations::PROFILES;
        $snapshots = $agents->mapWithKeys(fn ($agent) => [$agent->id => $operations->snapshot($agent)]);
        $conversations = $agents->mapWithKeys(fn ($agent) => [
            $agent->id => $agent->messages()->with(['admin:id,name', 'attachments:id,platform_ai_message_id,original_name,kind,size'])->latest()->limit(40)->get()->reverse()->values(),
        ]);
        $unreadCounts = PlatformAiMessage::where('role', 'assistant')->whereNull('read_at')->get()
            ->filter(fn ($message) => (bool) data_get($message->meta, 'proactive'))
            ->countBy('platform_ai_agent_id');
        $ownerContexts = PlatformAiOwnerContext::query()->orderBy('label')->get();
        $memories = PlatformAiMemory::with('agent:id,name')->where('status', 'active')
            ->orderByDesc('confirmed')->orderByDesc('importance')->latest()->limit(30)->get();
        $telegramBots = PlatformAiTelegramBot::with('agent')->orderBy('id')->get();
        $telegramGroup = PlatformAiTelegramGroup::where('platform_admin_id', auth('platform')->id())->latest()->first();
        $telegramIdentity = PlatformAiTelegramIdentity::where('platform_admin_id', auth('platform')->id())->latest()->first();
        $telegramUpdates = PlatformAiTelegramUpdate::with('bot.agent')->latest()->limit(20)->get();
        $telegramDeliveries = PlatformAiTelegramMessage::where('direction', 'outbound')->latest()->limit(20)->get();

        return view('platform.ai-team', compact('agents', 'tasks', 'draftArticles', 'taskMetrics', 'taskDatasetIsLimited', 'taskActivities', 'records', 'counts', 'connections', 'profiles', 'snapshots', 'conversations', 'unreadCounts', 'ownerContexts', 'memories', 'telegramBots', 'telegramGroup', 'telegramIdentity', 'telegramUpdates', 'telegramDeliveries'));
    }

    public function requestTelegramLink()
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $code = Str::upper(Str::random(4).'-'.Str::random(4));
        PlatformAiTelegramIdentity::updateOrCreate(['platform_admin_id' => auth('platform')->id()], [
            'telegram_user_id' => null, 'telegram_username' => null, 'status' => 'pending',
            'link_code_hash' => Hash::make($code), 'link_expires_at' => now()->addMinutes(10),
            'verified_at' => null, 'revoked_at' => null,
        ]);
        PlatformActivityLog::record('ai.telegram.link.request', 'Membuat kode tautan Telegram Office.');

        return back()->with('telegram_link_code', $code)->with('success', 'Kode tautan berlaku 10 menit.');
    }

    public function revokeTelegram()
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        PlatformAiTelegramIdentity::where('platform_admin_id', auth('platform')->id())->update(['status' => 'revoked', 'revoked_at' => now(), 'link_code_hash' => null]);
        PlatformAiTelegramGroup::where('platform_admin_id', auth('platform')->id())->update(['enabled' => false]);
        PlatformActivityLog::record('ai.telegram.revoke', 'Mencabut akses Telegram Office.');

        return back()->with('success', 'Akses Telegram Office dicabut.');
    }

    public function updateTelegramGroup(Request $request, PlatformAiTelegramGroup $group)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin() && $group->platform_admin_id === auth('platform')->id(), 403);
        $data = $request->validate([
            'mode' => 'required|in:smart_discussion', 'enabled' => 'nullable|boolean',
            'daily_briefing' => 'nullable|boolean', 'briefing_time' => 'required|date_format:H:i',
            'quiet_start' => 'required|date_format:H:i', 'quiet_end' => 'required|date_format:H:i',
            'severity' => 'required|in:low,medium,high', 'max_alerts_per_day' => 'required|integer|min:0|max:20',
        ]);
        $group->update(['mode' => $data['mode'], 'enabled' => (bool) ($data['enabled'] ?? false), 'notification_settings' => [
            'daily_briefing' => (bool) ($data['daily_briefing'] ?? false), 'briefing_time' => $data['briefing_time'],
            'quiet_start' => $data['quiet_start'], 'quiet_end' => $data['quiet_end'], 'timezone' => 'Asia/Jakarta',
            'severity' => $data['severity'], 'max_alerts_per_day' => $data['max_alerts_per_day'],
        ]]);
        PlatformActivityLog::record('ai.telegram.group.update', 'Memperbarui pengaturan Telegram Office.', $group);

        return back()->with('success', 'Pengaturan Telegram Office disimpan.');
    }

    public function checkTelegramBots(PlatformTelegramBotRegistry $registry)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        foreach (PlatformAiTelegramBot::all() as $bot) {
            $token = $registry->token($bot);
            if (! $token) {
                continue;
            }
            try {
                $me = Http::timeout(8)->get("https://api.telegram.org/bot{$token}/getMe")->json();
                $webhook = Http::timeout(8)->get("https://api.telegram.org/bot{$token}/getWebhookInfo")->json();
                $ok = data_get($me, 'ok') === true;
                $bot->update([
                    'telegram_bot_id' => $ok ? data_get($me, 'result.id') : $bot->telegram_bot_id,
                    'username' => $ok ? data_get($me, 'result.username') : $bot->username,
                    'webhook_status' => filled(data_get($webhook, 'result.url')) ? 'connected' : 'pending',
                    'last_health_at' => now(), 'last_error' => $ok ? data_get($webhook, 'result.last_error_message') : 'Token bot ditolak Telegram.',
                ]);
            } catch (\Throwable $e) {
                $bot->update(['last_health_at' => now(), 'last_error' => class_basename($e)]);
            }
        }
        PlatformActivityLog::record('ai.telegram.health', 'Memeriksa kesehatan tujuh bot Telegram Office.');

        return back()->with('success', 'Pemeriksaan koneksi bot selesai.');
    }

    public function chat(Request $request, PlatformAiAgent $agent, PlatformAiOperations $operations, PlatformAiAttachmentService $attachments)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'message' => 'nullable|required_without:files|string|max:4000',
            'files' => 'nullable|required_without:message|array|max:'.PlatformAiAttachmentService::MAX_FILES,
            'files.*' => 'file|max:5120',
        ]);
        $question = trim($data['message'] ?? '') ?: 'Tolong baca file ini dan beri tahu aku temuan pentingnya.';
        $approved = $operations->approveFromChat($agent, $question, auth('platform')->id());
        $facts = $approved ? ['Pemilik baru saja menyetujui tugas: '.implode('; ', $approved).'. Sistem sudah menjalankannya di latar belakang dan hasilnya akan masuk ke chat agen penerima begitu selesai (biasanya beberapa menit). Hasilnya BELUM ada, jangan mengarang isinya.'] : [];
        $savedFiles = $attachments->store(auth('platform')->user(), $agent, $request->file('files', []));
        $admin = auth('platform')->user();
        $result = $operations->reply($agent, $question, $savedFiles, $facts, $admin);
        $userMessage = $agent->messages()->create([
            'platform_admin_id' => auth('platform')->id(), 'role' => 'user', 'content' => $question,
            'meta' => ['attachments' => collect($savedFiles)->pluck('original_name')->all()],
        ]);
        collect($savedFiles)->each->update(['platform_ai_message_id' => $userMessage->id]);
        $context = app(PlatformAiContext::class);
        $context->rememberExplicitOwnerStatement($agent, $admin, $userMessage, $question);
        $assistantMessage = $agent->messages()->create([
            'role' => 'assistant', 'content' => $result['content'],
            'meta' => ['mode' => $result['mode'], 'snapshot' => $result['snapshot'], 'suggestions' => $result['suggestions'], 'proposed_tasks' => $result['created_tasks'] ?? []],
            'read_at' => now(),
        ]);
        $context->reviseConversationState($agent, $admin, $question, $result['created_tasks'] ?? [], $assistantMessage->content);
        PlatformActivityLog::record('ai.agent.chat', "Berdiskusi dengan {$agent->name}.", $assistantMessage, metadata: ['mode' => $result['mode']]);

        return response()->json([
            'user' => ['id' => $userMessage->id, 'role' => 'user', 'content' => $userMessage->content, 'attachments' => collect($savedFiles)->map(fn ($file) => ['name' => $file->original_name, 'kind' => $file->kind, 'size' => $file->size])->values(), 'created_at' => $userMessage->created_at->toIso8601String()],
            'assistant' => ['id' => $assistantMessage->id, 'role' => 'assistant', 'content' => $assistantMessage->content, 'mode' => $result['mode'], 'created_at' => $assistantMessage->created_at->toIso8601String()],
            'suggestions' => $result['suggestions'],
        ]);
    }

    public function markRead(PlatformAiAgent $agent)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $agent->messages()->where('role', 'assistant')->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function run(PlatformAiAgent $agent, PlatformAiOperations $operations)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $task = $operations->run($agent, true);
        PlatformActivityLog::record('ai.agent.run', "Menjalankan agen {$agent->name}.", $task);

        return back()->with('success', "{$agent->name} selesai menganalisis data.");
    }

    public function updateAgent(Request $request, PlatformAiAgent $agent)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $data = $request->validate(['status' => 'required|in:active,paused', 'daily_budget' => 'required|integer|min:0|max:100000000']);
        $agent->update($data);
        PlatformActivityLog::record('ai.agent.update', "Memperbarui pengaturan {$agent->name}.", $agent, metadata: $data);

        return back()->with('success', 'Pengaturan agen disimpan.');
    }

    public function storeRecord(Request $request)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'kind' => 'required|in:content,campaign,lead,ticket,finance', 'title' => 'required|string|max:180',
            'status' => 'required|string|max:40', 'source' => 'required|string|max:80',
            'amount' => 'nullable|numeric|min:0', 'score' => 'nullable|integer|min:0|max:100',
            'notes' => 'nullable|string|max:2000', 'url' => 'nullable|url|max:1000',
        ]);
        $record = PlatformAiRecord::create([
            'kind' => $data['kind'], 'title' => $data['title'], 'status' => $data['status'], 'source' => $data['source'],
            'amount' => $data['amount'] ?? null, 'score' => $data['score'] ?? null,
            'data' => array_filter(['notes' => $data['notes'] ?? null, 'url' => $data['url'] ?? null]),
            'occurred_at' => now(), 'created_by' => auth('platform')->id(),
        ]);
        PlatformActivityLog::record('ai.record.create', "Menambahkan {$record->kind}: {$record->title}.", $record);

        return back()->with('success', 'Data operasional ditambahkan.');
    }

    public function storeOwnerContext(Request $request)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'key' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9_]+$/'],
            'label' => 'required|string|max:120',
            'value' => 'required|string|max:4000',
        ]);
        $context = PlatformAiOwnerContext::updateOrCreate(['key' => $data['key']], $data + [
            'confirmed' => true,
            'updated_by' => auth('platform')->id(),
        ]);
        PlatformActivityLog::record('ai.context.update', "Memperbarui konteks pemilik: {$context->label}.", $context);

        return back()->with('success', 'Konteks pemilik disimpan dan berlaku untuk percakapan berikutnya.');
    }

    public function updateMemory(Request $request, PlatformAiMemory $memory)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'statement' => 'required|string|max:1000',
            'importance' => 'required|integer|min:1|max:100',
        ]);
        $replacement = DB::transaction(function () use ($memory, $data) {
            $content = (array) $memory->content;
            $content['statement'] = $data['statement'];
            $replacement = PlatformAiMemory::create([
                'scope' => $memory->scope, 'platform_admin_id' => $memory->platform_admin_id,
                'platform_ai_agent_id' => $memory->platform_ai_agent_id, 'category' => $memory->category,
                'memory_key' => $memory->memory_key, 'content' => $content,
                'source_message_id' => $memory->source_message_id, 'source_type' => 'owner_correction',
                'confidence' => 1, 'importance' => $data['importance'], 'confirmed' => true,
                'last_confirmed_at' => now(), 'version' => $memory->version + 1,
            ]);
            $memory->update(['status' => 'superseded', 'superseded_by' => $replacement->id]);

            return $replacement;
        });
        PlatformActivityLog::record('ai.memory.update', "Mengoreksi memori AI #{$memory->id} menjadi versi {$replacement->version}.", $replacement);

        return back()->with('success', 'Memori dikoreksi dan dikonfirmasi.');
    }

    public function deactivateMemory(PlatformAiMemory $memory)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $memory->update(['status' => 'inactive']);
        PlatformActivityLog::record('ai.memory.deactivate', "Menonaktifkan memori AI #{$memory->id}.", $memory);

        return back()->with('success', 'Memori dinonaktifkan.');
    }

    public function storeDiscussion(Request $request)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'objective' => 'required|string|max:500',
            'agent_ids' => 'required|array|min:2|max:4',
            'agent_ids.*' => 'integer|distinct|exists:platform_ai_agents,id',
            'chair_agent_id' => 'nullable|integer|exists:platform_ai_agents,id',
        ]);
        $discussion = PlatformAiDiscussion::create([
            'created_by' => auth('platform')->id(), 'chair_agent_id' => $data['chair_agent_id'] ?? null,
            'objective' => $data['objective'], 'status' => 'pending',
            'limits' => ['max_agents' => 4, 'max_rounds' => 1, 'agent_ids' => $data['agent_ids']],
        ]);
        RunPlatformAiDiscussion::dispatchAfterResponse($discussion->id, auth('platform')->id(), $data['agent_ids']);
        PlatformActivityLog::record('ai.discussion.create', "Memulai diskusi tim: {$discussion->objective}.", $discussion);

        return back()->with('success', 'Diskusi tim dimulai. Kontribusi setiap agen akan dicatat.');
    }

    public function decide(Request $request, PlatformAiTask $task, PlatformAiOperations $operations)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'message' => 'nullable|string|max:600']);
        $decision = $data['decision'];
        abort_unless($task->status === 'proposed', 422);

        // Harga khusus: diputuskan lewat CommercialApproval (cek hash isi, versi, aktor), tidak pernah dieksekusi agen.
        if ($task->type === 'commercial_proposal') {
            $proposal = \App\Models\PlatformAiCommercialProposal::find(data_get($task->payload, 'proposal_id'));
            abort_unless($proposal, 422);
            $result = app(\App\Services\PlatformAgents\Sales\CommercialApproval::class)->decide($proposal, auth('platform')->user(), $decision, $data['message'] ?? null, (string) data_get($task->payload, 'terms_hash'));

            return back()->with($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Keputusan harga khusus tersimpan. Sampaikan sendiri ke prospek bila disetujui.' : $result['reason']);
        }

        if ($decision === 'reject') {
            $task->update(['status' => 'rejected']);
            if (data_get($task->payload, 'prospect_id')) {
                app(\App\Services\PlatformAgents\ProspectDesk::class)->markRejected($task);
            }
            PlatformActivityLog::record('ai.task.reject', "Menolak tugas {$task->title}.", $task);

            return back()->with('success', 'Tugas ditolak.');
        }

        $task->update(['status' => 'approved', 'approved_by' => auth('platform')->id(), 'approved_at' => now(), 'idempotency_key' => (string) Str::uuid()]);
        PlatformActivityLog::record('ai.task.approve', "Menyetujui tugas {$task->title}.", $task);

        if ($task->type !== 'whatsapp_draft') {
            if ($operations->canExecute($task->fresh())) {
                $operations->dispatchExecution($task->fresh());

                return back()->with('success', "Disetujui. {$task->agent->name} mulai mengerjakan; hasilnya masuk ke chat-nya.");
            }

            return back()->with('success', 'Tugas disetujui. Eksekusi eksternal tetap menunggu koneksi resmi.');
        }

        // Manusia boleh menyunting pesan sebelum kirim; yang terkirim adalah teks yang disetujui.
        $message = trim($data['message'] ?? '') ?: $task->summary;
        $result = app(PlatformWhatsApp::class)->send((string) data_get($task->payload, 'phone'), $message);
        if ($result['ok']) {
            $task->update(['summary' => $message, 'status' => 'completed', 'executed_at' => now(), 'result' => ['sent' => true], 'error' => null]);
            if (data_get($task->payload, 'prospect_id')) {
                app(\App\Services\PlatformAgents\ProspectDesk::class)->markSent($task);
            }
            PlatformActivityLog::record('ai.whatsapp.sent', "WhatsApp terkirim: {$task->title}.", $task, metadata: ['business_id' => data_get($task->payload, 'business_id')]);
            // Simpan di kotak WA supaya Adit tahu apa yang sudah dibalas di percakapan berikutnya.
            if ($phone = PlatformWhatsApp::normalize((string) data_get($task->payload, 'phone'))) {
                PlatformAiWhatsAppMessage::create(['direction' => 'outbound', 'phone' => $phone, 'body' => $message, 'business_id' => data_get($task->payload, 'business_id') ?? data_get($task->payload, 'matched_business_id'), 'platform_ai_task_id' => $task->id]);
            }

            return back()->with('success', 'Disetujui dan WhatsApp terkirim.');
        }
        $task->update(['summary' => $message, 'error' => $result['error']]);

        return back()->with('success', 'Disetujui, tetapi belum terkirim: '.$result['error']);
    }

    public function storeTask(Request $request, PlatformAiOperations $operations)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'platform_ai_agent_id' => 'required|exists:platform_ai_agents,id',
            'title' => 'required|string|max:180',
            'summary' => 'required|string|max:2000',
            'risk' => 'required|in:low,medium,high',
            'scheduled_for' => 'nullable|date',
        ]);
        $agent = PlatformAiAgent::findOrFail($data['platform_ai_agent_id']);
        $isWatik = $agent->key === 'seo';
        $task = PlatformAiTask::create($data + [
            'type' => $isWatik ? 'seo_article' : 'manual',
            'status' => $isWatik ? 'approved' : 'proposed', 'requires_approval' => true,
            'idempotency_key' => $isWatik ? (string) Str::uuid() : null,
            'payload' => ['created_manually' => true, 'stage' => $isWatik ? 'drafting' : null],
        ]);
        PlatformActivityLog::record('ai.task.create', "Membuat tugas {$task->title}.", $task);

        if ($isWatik) {
            $operations->dispatchExecution($task);

            return back()->with('success', 'Watik langsung mengerjakan draf. Review hasilnya di Output AI, lalu pindahkan ke Selesai untuk terbit.');
        }

        return back()->with('success', 'Tugas baru masuk To Do List.');
    }

    public function updateTask(Request $request, PlatformAiTask $task)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'platform_ai_agent_id' => 'required|exists:platform_ai_agents,id',
            'title' => 'required|string|max:180',
            'summary' => 'required|string|max:4000',
            'risk' => 'required|in:low,medium,high',
            'scheduled_for' => 'nullable|date',
            'labels' => 'nullable|string|max:500',
        ]);
        $labels = collect(explode(',', (string) ($data['labels'] ?? '')))
            ->map(fn ($label) => trim($label))->filter()->unique()->take(8)->values()->all();
        $payload = (array) $task->payload;
        $payload['labels'] = $labels;
        unset($data['labels']);
        $task->update($data + ['payload' => $payload]);
        PlatformActivityLog::record('ai.task.update', "Memperbarui detail tugas {$task->title}.", $task, metadata: ['labels' => $labels]);

        return back()->with('success', 'Detail tugas disimpan.');
    }

    public function commentTask(Request $request, PlatformAiTask $task)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $comment = $request->validate(['comment' => 'required|string|max:1000'])['comment'];
        PlatformActivityLog::record('ai.task.comment', Str::limit($comment, 240), $task, metadata: ['comment' => $comment]);

        return back()->with('success', 'Komentar ditambahkan.');
    }

    public function attachTask(Request $request, PlatformAiTask $task)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $file = $request->validate([
            'attachment' => 'required|file|max:10240|mimes:pdf,xlsx,xls,csv,txt,md,json,png,jpg,jpeg,webp,doc,docx',
        ])['attachment'];
        $id = (string) Str::uuid();
        $path = $file->storeAs("platform-ai/tasks/{$task->id}", $id.'.'.$file->getClientOriginalExtension(), 'local');
        $payload = (array) $task->payload;
        $attachments = collect(data_get($payload, 'attachments', []))->push([
            'id' => $id, 'name' => $file->getClientOriginalName(), 'path' => $path,
            'size' => $file->getSize(), 'mime' => $file->getMimeType(),
            'uploaded_by' => auth('platform')->id(), 'uploaded_at' => now()->toIso8601String(),
        ])->take(-10)->values()->all();
        $payload['attachments'] = $attachments;
        $task->update(['payload' => $payload]);
        PlatformActivityLog::record('ai.task.attachment', "Menambahkan lampiran {$file->getClientOriginalName()}.", $task, metadata: ['attachment_id' => $id]);

        return back()->with('success', 'Lampiran ditambahkan.');
    }

    public function downloadTaskAttachment(PlatformAiTask $task, string $attachment)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $file = collect(data_get($task->payload, 'attachments', []))->firstWhere('id', $attachment);
        abort_unless($file && Storage::disk('local')->exists($file['path']), 404);

        return Storage::disk('local')->download($file['path'], $file['name']);
    }

    public function archiveTask(PlatformAiTask $task)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $payload = (array) $task->payload;
        $payload['archived'] = true;
        $payload['archived_at'] = now()->toIso8601String();
        $task->update(['payload' => $payload]);
        PlatformActivityLog::record('ai.task.archive', "Mengarsipkan tugas {$task->title}.", $task);

        return back()->with('success', 'Tugas diarsipkan.');
    }

    public function moveTask(Request $request, PlatformAiTask $task, PlatformAiOperations $operations)
    {
        abort_unless(auth('platform')->user()->isSuperAdmin(), 403);
        $status = $request->validate(['status' => 'required|in:proposed,approved,completed,rejected'])['status'];
        // Pesan keluar hanya boleh lewat tombol Setujui & kirim, supaya tidak ada jalan pintas tanpa pengiriman tercatat.
        // Harga khusus hanya diputuskan lewat tombol keputusan (cek hash & versi), tidak lewat geser kartu.
        // Ditolak dengan pesan yang terbaca di papan, bukan halaman error; kartu tetap di tempatnya.
        $blocked = match (true) {
            $task->type === 'whatsapp_draft' && in_array($status, ['approved', 'completed'], true)
                => 'Draf WhatsApp hanya bisa dikirim lewat tombol "Setujui & kirim" di detail tugas, tidak dengan menggeser kartu.',
            $task->type === 'commercial_proposal'
                => 'Harga khusus diputuskan lewat tombol Setujui/Tolak di detail tugas, tidak dengan menggeser kartu.',
            $task->agent?->key === 'seo' && $task->type === 'seo_article' && $status === 'completed' && blank(data_get($task->result, 'draft_article_id'))
                => 'Draf Watik belum siap. Biarkan tugas di Berjalan sampai artikel dan gambarnya muncul di Output AI.',
            default => null,
        };
        if ($blocked) {
            return $request->expectsJson()
                ? response()->json(['message' => $blocked], 422)
                : back()->withErrors(['status' => $blocked]);
        }

        if ($task->agent?->key === 'seo' && $task->type === 'seo_article' && $status === 'completed') {
            $draft = SeoArticle::findOrFail(data_get($task->result, 'draft_article_id'));
            try {
                $article = app(WatikWriter::class)->publishDraft($draft);
            } catch (\Throwable $e) {
                return back()->withErrors(['status' => mb_substr($e->getMessage(), 0, 300)]);
            }
            $result = array_merge((array) $task->result, [
                'report' => "Artikel sudah terbit: {$article->title}.",
                'article_id' => $article->id,
                'article_url' => route('articles.show', $article->slug),
            ]);
            $payload = (array) $task->payload;
            $payload['stage'] = 'published';
            $task->update([
                'status' => 'completed', 'approved_by' => auth('platform')->id(), 'approved_at' => now(),
                'executed_at' => now(), 'result' => $result, 'payload' => $payload, 'error' => null,
            ]);
            PlatformActivityLog::record('ai.task.publish', "Menyetujui dan menerbitkan {$article->title}.", $task);

            return back()->with('success', 'Artikel Watik sudah diterbitkan.');
        }
        $changes = ['status' => $status];
        if ($status === 'approved') {
            $draftReady = $task->agent?->key === 'seo' && filled(data_get($task->result, 'draft_article_id'));
            $changes += ['approved_by' => auth('platform')->id(), 'approved_at' => now(), 'error' => null];
            if (! $draftReady) {
                $changes += ['idempotency_key' => (string) Str::uuid(), 'executed_at' => null];
            }
        }
        if ($status === 'completed') {
            $changes['executed_at'] = now();
        }
        $task->update($changes);
        PlatformActivityLog::record('ai.task.move', "Memindahkan {$task->title} ke {$status}.", $task, metadata: ['status' => $status]);
        if ($status === 'approved' && $operations->canExecute($task->fresh())) {
            $operations->dispatchExecution($task->fresh());

            return back()->with('success', "Tugas dipindahkan. {$task->agent->name} mulai mengerjakan; hasilnya masuk ke chat-nya.");
        }

        return back()->with('success', 'Tugas berhasil dipindahkan.');
    }
}
