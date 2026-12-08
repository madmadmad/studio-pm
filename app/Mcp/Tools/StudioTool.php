<?php

namespace App\Mcp\Tools;

use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Support\RichText;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tool;

// What the studio's MCP tools share: who's asking (the Passport token's
// staff member -- routes/ai.php, EnsureMcpUser), links back into the app,
// and the same short shapes for a project, task or time entry wherever
// one turns up in a result.
abstract class StudioTool extends Tool
{
    // The permission a tool needs ('expenses', 'bookkeeping'), if any: one
    // the staff member doesn't have isn't offered to them at all.
    protected ?string $permission = null;

    public function shouldRegister(): bool
    {
        if ($this->permission === null) {
            return true;
        }
        $user = auth()->user() ?? auth('api')->user();

        return $user instanceof User && $user->hasPermission($this->permission);
    }

    protected function actor(Request $request): User
    {
        return $request->user();
    }

    // The books are only for those with the permission ('expenses' or
    // 'bookkeeping'); a change, never for the accountant (read-only).
    protected function requirePermission(User $user, string $permission, bool $write = false): void
    {
        if (! $user->hasPermission($permission) || ($write && $user->isAccountant())) {
            throw new \Illuminate\Auth\Access\AuthorizationException('This needs the '.ucfirst($permission).' permission in the studio app.');
        }
    }

    // Dollars from cents, for results.
    protected function dollars(?int $cents): ?float
    {
        return $cents === null ? null : round($cents / 100, 2);
    }

    protected function expenseSummary(\App\Models\Expense $expense): array
    {
        return [
            'id' => $expense->id,
            'date' => $expense->date?->toDateString(),
            'name' => $expense->name,
            'amount' => (float) $expense->amount,
            'category' => $expense->category?->only('id', 'name'),
            'vendor' => $expense->vendor?->only('id', 'name'),
            'project' => $expense->project ? ['id' => $expense->project->id, 'name' => $expense->project->name] : null,
            'billable' => (bool) $expense->is_billable,
            'billing_status' => $expense->billing_status,
            'paid_from' => $expense->paidFrom?->name,
            // Where it came from: the card's bank feed, a bank statement
            // line, or typed in / imported (the label says which).
            'source' => $expense->plaid_transaction_id && ! $expense->plaid_matched ? 'bank feed' : ($expense->source_label ?: 'entered'),
            'matched_to_bank_charge' => (bool) $expense->plaid_matched,
            'has_receipt' => (bool) $expense->receipt_path,
            'notes' => $expense->notes,
            'url' => $this->link('/expenses?q='.rawurlencode($expense->name)),
        ];
    }

    protected function link(string $path): string
    {
        return url($path);
    }

    protected function projectSummary(Project $project): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'status' => $project->status,
            'company' => $project->company ? ['id' => $project->company->id, 'name' => $project->company->name] : null,
            'url' => $this->link("/projects/{$project->id}"),
        ];
    }

    protected function taskSummary(Task $task): array
    {
        return [
            'id' => $task->id,
            'title' => $task->title,
            'status' => $task->status,
            'assignee' => $task->assignee,
            'due_date' => $task->due_date?->toDateString(),
            'visible_to_client' => (bool) $task->visible_to_client,
            'project' => $task->project ? ['id' => $task->project->id, 'name' => $task->project->name] : null,
            // Its checklist, when loaded (in order).
            ...($task->relationLoaded('subtasks') ? ['subtasks' => $task->subtasks->map(fn ($s) => [
                'id' => $s->id,
                'title' => $s->title,
                'status' => $s->status ?? 'todo',
                'assignee' => $s->assignee,
            ])->all()] : []),
            // Tasks open in a drawer on their project's Tasks tab.
            'url' => $this->link("/projects/{$task->project_id}?tab=Tasks"),
        ];
    }

    protected function timeEntrySummary(TimeEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'date' => $entry->date?->toDateString(),
            'hours' => (float) $entry->hours,
            'note' => $entry->note,
            'billable' => (bool) $entry->billable,
            'billed' => (bool) $entry->billed,
            'person' => $entry->user ? ['id' => $entry->user->id, 'name' => $entry->user->name] : null,
            'project' => $entry->project ? ['id' => $entry->project->id, 'name' => $entry->project->name] : null,
            'task' => $entry->task ? ['id' => $entry->task->id, 'title' => $entry->task->title] : null,
            'service' => $entry->service ? ['id' => $entry->service->id, 'name' => $entry->service->name] : null,
            'url' => $this->link("/projects/{$entry->project_id}?tab=Time"),
        ];
    }

    // Text from the client (Markdown or plain) as the rich text the
    // proposal editor saves: Markdown rendered with any raw HTML stripped,
    // then cut down to the editor's own tags with no attributes.
    protected function richText(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }

        return RichText::toSafeHtml(Str::markdown($text, ['html_input' => 'strip', 'allow_unsafe_links' => false]));
    }
}
