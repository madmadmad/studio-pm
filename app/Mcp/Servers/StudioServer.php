<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\CreateInvoiceDraftTool;
use App\Mcp\Tools\CreateProposalDraftTool;
use App\Mcp\Tools\CreateSubtaskTool;
use App\Mcp\Tools\CreateTaskTool;
use App\Mcp\Tools\GetProjectTool;
use App\Mcp\Tools\ListCompaniesTool;
use App\Mcp\Tools\ListContactsTool;
use App\Mcp\Tools\ListProjectsTool;
use App\Mcp\Tools\ListTasksTool;
use App\Mcp\Tools\ListUnbilledTimeTool;
use App\Mcp\Tools\LogTimeTool;
use App\Mcp\Tools\UpdateSubtaskTool;
use App\Mcp\Tools\UpdateTaskTool;
use App\Mcp\Tools\AddStatementLineTool;
use App\Mcp\Tools\DraftJournalEntryTool;
use App\Mcp\Tools\Get1099ReportTool;
use App\Mcp\Tools\GetAccountActivityTool;
use App\Mcp\Tools\GetReconciliationTool;
use App\Mcp\Tools\LinkStatementLinesTool;
use App\Mcp\Tools\ListBookkeepingSetupTool;
use App\Mcp\Tools\ListExpensesTool;
use App\Mcp\Tools\SaveExpenseRuleTool;
use App\Mcp\Tools\SaveVendorTool;
use App\Mcp\Tools\UpdateExpenseTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

// The studio app for Claude (routes/ai.php): read projects, clients,
// contacts, tasks and unbilled time; create and update tasks, log time and
// save proposal and invoice drafts; and the books -- sort expenses, vendors
// and bank-charge rules, work through a bank reconciliation, and draft (never
// post) journal entries -- as the signed-in staff member, within their
// permissions. Nothing here sends, accepts, emails or deletes anything.
#[Name('Madhouse Studio')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
The studio's project-management app: clients (companies) and their contacts, projects, tasks, time tracking, proposals, and the books. You act as the signed-in staff member and see only what they can.
- Look things up first: list_projects / get_project, list_companies, list_contacts, list_tasks, list_bookkeeping_setup. Use the IDs they return.
- create_task (optionally with subtasks), create_subtask, update_task, update_subtask and log_time change the app straight away; confirm details with the user when unsure (which project, how many hours, which day).
- create_proposal_draft and create_invoice_draft only save a draft for the team to review and send in the app. An invoice is project work (on one of the client's projects, no category), hosting (category "Hosting", no project) or shared costs billed on to Madhouse Films at cost (category "Shared Costs", no project). A repeating invoice is a draft with repeat set, issued on the date the client should next be billed; it starts repeating once sent in the app. Nothing here sends, accepts or emails proposals or invoices, or deletes anything.
- Every result has a url back into the app; share it.

The books (Expenses and Bookkeeping permissions). The person you're helping may not be an accountant: explain in plain words, show the figures you found, and say what you'll change before changing it.
- Where expenses come from: Capital One card charges arrive from the bank feed every few hours once they post (pending charges wait a day or two). Everything paid from Waterford checking (checks, ACH, rent, utilities, insurance) is entered by hand in the app or added from the bank statement. History before December 2026 came from Bonsai.
- Sorting: update_expense sets category, vendor, project and billable. A charge that recurs should get a rule (save_expense_rule) so it sorts itself next time. Studio conventions: MOO is always Printing; Framer is Hosting (the studio's own, not billable); Google Ads and Facebook ads are Advertising on Mercy College Digital Advertising, billable. When you don't know what a charge was, ask; don't guess.
- Vendors and 1099s: give an expense its vendor. Only payments by check or ACH count toward a 1099 (card payments are reported by the card company); payroll never does. The 2026 threshold is $2,000. The CPA files the 1099s from the list on Expenses > Vendors; W-9s are uploaded there, and tax ID numbers are never typed in.
- Reconciling a statement: get_reconciliation shows the difference, the statement lines with no match, and the book lines no statement line is matched to. For each unmatched statement line, decide:
  1. Already in the books but only as a group (one deposit for several invoice payments; several checks for one payment): link_statement_lines. Nothing new is posted.
  2. Never recorded at all: add_statement_line, then sort the new expense with update_expense.
  3. Needs a correcting entry: draft_journal_entry.
  Never add a line that's already in the books: it would be counted twice.
- Payroll: pay runs from Bonsai (through Nov 30, 2026) are three expenses (Data Service Payroll, Employer Tax, Simple IRA Employer Match) paid from Payroll Clearing. The bank's Data Service debit and the American Funds retirement debit each settle that run: debit Payroll Clearing, credit Checking, dated the day they hit the bank. What's left (recently $351.84 a run) is the employees' health insurance deduction: debit Payroll Clearing, credit Health & Life Insurance. Those entries are drafts (draft_journal_entry), never add_statement_line. get_account_activity on payroll_clearing shows what's still unsettled. New pay runs are entered by Bill from the Data Service report (Bookkeeping > Journal > Payroll), not as expenses.
- Journal entries are only ever drafts: draft_journal_entry saves one for Bill or the accountant to post on Bookkeeping > Journal. Write the reason so they can check it without asking: what happened, the amounts and dates you found, and why this fixes it. Reopening a finished statement, deleting expenses and changing amounts or dates are done in the app by Bill.
TEXT)]
class StudioServer extends Server
{
    protected array $tools = [
        ListProjectsTool::class,
        GetProjectTool::class,
        ListCompaniesTool::class,
        ListContactsTool::class,
        ListTasksTool::class,
        ListUnbilledTimeTool::class,
        CreateTaskTool::class,
        UpdateTaskTool::class,
        CreateSubtaskTool::class,
        UpdateSubtaskTool::class,
        LogTimeTool::class,
        CreateProposalDraftTool::class,
        CreateInvoiceDraftTool::class,
        // The books, for those with the Expenses / Bookkeeping permissions.
        ListBookkeepingSetupTool::class,
        ListExpensesTool::class,
        UpdateExpenseTool::class,
        SaveVendorTool::class,
        SaveExpenseRuleTool::class,
        Get1099ReportTool::class,
        GetAccountActivityTool::class,
        GetReconciliationTool::class,
        AddStatementLineTool::class,
        LinkStatementLinesTool::class,
        DraftJournalEntryTool::class,
    ];

    // Every tool on one page.
    public int $defaultPaginationLength = 50;

    protected array $resources = [];

    protected array $prompts = [];
}
