<?php

namespace App\Modules\Governance\Enums;

/** Daftar izin. Harus sama dengan check constraint role_permissions. */
enum Permission: string
{
    case ViewStatusReason = 'org.view_status_reason';
    case ManageUnits = 'units.manage';
    case ManagePositions = 'positions.manage';
    case ManageTerms = 'terms.manage';
    case ManageAssignments = 'assignments.manage';
    case RecognizeChapterHead = 'chapter_heads.recognize';
    case ManageMembers = 'members.manage';
    case VerifyPayments = 'payments.verify';
    case RecordCash = 'cash.record';
    case PublishReports = 'reports.publish';
    case ReviewPartnerDocuments = 'partners.review_documents';
    case ApprovePartnerMaterial = 'partners.approve_material';
    case PayOrgBills = 'org_bills.pay';
    case DecideMemberRegistrations = 'member_registrations.decide';
    case ScreenChapterRegistrations = 'chapter_registrations.screen';
    case ModerateChapterRegistrations = 'chapter_registrations.moderate';
    case ViewMembers = 'members.view';
    case ManageDues = 'dues.manage';
    case ModerateContent = 'content.moderate';
    case ManageForumCategories = 'forum_categories.manage';
    case PartnerLocalInput = 'partners.local_input';
    case RevokePartners = 'partners.revoke';
    case ManageEvents = 'events.manage';
    case SellMerchandise = 'merchandise.sell';
    case ScreenChapterHeads = 'chapter_heads.screen';
    case ModerateChapterHeads = 'chapter_heads.moderate';
    case ManageDocuments = 'documents.manage';
    case RecordDecisions = 'decisions.record';
    case ReviewAppeals = 'appeals.review';
    case ManageElections = 'elections.organize';
    case ApprovePaidEvents = 'events.approve_paid';
}
