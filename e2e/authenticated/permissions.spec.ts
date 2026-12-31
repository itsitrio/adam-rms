import { test, expect, dbQuery, formData, mentions, seedTenants, snapshot, succeeded, type Params, type Tenant } from "../tenants";
import { withBeta } from "../betaFeatures";
import { startFakeS3 } from "../s3";

/**
 * Instance permissions: a user whose position lacks the permission an endpoint needs is refused, and
 * nothing changes. The limited user in business A only has the view permissions listed in
 * setup/tenants.php (LIMITED_PERMISSIONS). Each case also runs as A's full-access user as a control, so a
 * malformed request can't pass by failing for another reason; the tenants are re-seeded afterwards.
 *
 * Characterisation tests: a case that currently lets the limited user through is marked test.fixme.
 */

type ApiCase = { endpoint: string; /** Tells apart cases for the same endpoint */ label?: string; permission: string; params: (a: Tenant) => Params; fixme?: string; /** Turns on a setting the endpoint is behind, and `after` puts it back */ before?: (a: Tenant) => void; after?: () => void };

const writeCases: ApiCase[] = [
  // Projects
  { endpoint: "/api/projects/new.php", permission: "PROJECTS:CREATE", params: (a) => ({ projects_name: "New by e2e", projects_manager: a.users.full.id, projectsType_id: a.projectTypeId }) },
  { endpoint: "/api/projects/changeName.php", permission: "PROJECTS:EDIT:NAME", params: (a) => ({ projects_id: a.projectId, projects_name: "Renamed by e2e" }) },
  // Saved views of the Projects page: sharing one, and changing one somebody else shared or that is only theirs
  { endpoint: "/api/projects/listViews/save.php", label: "sharing", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ name: "View by e2e", params: '{"view":"table"}', shared: 1 }) },
  { endpoint: "/api/projects/listViews/save.php", label: "a shared view", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: (a) => ({ projectsListViews_id: a.sharedListViewId, name: "Renamed by e2e" }) },
  { endpoint: "/api/projects/listViews/delete.php", label: "a shared view", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: (a) => ({ projectsListViews_id: a.sharedListViewId }) },
  { endpoint: "/api/projects/listViews/save.php", label: "a private view", permission: "only its owner", params: (a) => ({ projectsListViews_id: a.privateListViewId, name: "Renamed by e2e" }) },
  { endpoint: "/api/projects/listViews/delete.php", label: "a private view", permission: "only its owner", params: (a) => ({ projectsListViews_id: a.privateListViewId }) },
  { endpoint: "/api/projects/changePaymentCollection.php", permission: "PROJECTS:EDIT:PAYMENT_COLLECTION", params: (a) => ({ projects_id: a.projectId, projects_collectionStatus: "COLLECTIONS", projects_paymentDueDate: "2030-02-01" }) },
  { endpoint: "/api/projects/changeInvoiceDueDate.php", permission: "PROJECTS:EDIT:PAYMENT_COLLECTION", params: (a) => ({ projects_id: a.projectId, action: "lock", projects_invoiceDueDate: "2030-02-01" }) },
  { endpoint: "/api/projects/changeCallSheetNotes.php", permission: "PROJECTS:PROJECT_CREW:EDIT", params: (a) => ({ projects_id: a.projectId, projects_callSheetNotes: "Changed by e2e" }) },
  { endpoint: "/api/projects/documents/setStatus.php", permission: "PROJECTS:QUOTES:ACCEPT", params: (a) => ({ documents_id: a.quoteDocumentId, status: "accepted", date: "2030-01-05", name: "Accepted by e2e" }) },
  { endpoint: "/api/projects/documents/saveImported.php", permission: "PROJECTS:PROJECT_PAYMENTS:CREATE", params: (a) => ({ documents_id: a.importedQuoteId, date: "2020-02-01" }) },
  { endpoint: "/api/projects/documents/lockImported.php", permission: "PROJECTS:PROJECT_PAYMENTS:VIEW", params: (a) => ({ documents_id: a.importedQuoteId }) },
  { endpoint: "/api/projects/documents/deleteImported.php", permission: "PROJECTS:PROJECT_PAYMENTS:DELETE", params: (a) => ({ documents_id: a.importedQuoteId }) },
  { endpoint: "/api/projects/documents/setInvoiceStatus.php", permission: "PROJECTS:PROJECT_PAYMENTS:CREATE", params: (a) => ({ documents_id: a.invoiceDocumentId, status: "draft" }) },
  { endpoint: "/api/projects/documents/setInvoiceStatus.php", permission: "PROJECTS:PROJECT_PAYMENTS:DELETE", params: (a) => ({ documents_id: a.invoiceDocumentId, status: "void", reason: "Voided by e2e" }) },
  { endpoint: "/api/projects/changePublishedNames.php", permission: "PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES", params: (a) => ({ projects_id: a.projectId, projects_publishedNames: 1 }) },
  { endpoint: "/api/projects/changeStatus.php", permission: "PROJECTS:EDIT:STATUS", params: (a) => ({ projects_id: a.projectId, projectsStatuses_id: a.projectStatusIds.second }) },
  { endpoint: "/api/projects/archive.php", permission: "PROJECTS:ARCHIVE", params: (a) => ({ projects_id: a.projectId }) },
  { endpoint: "/api/projects/delete.php", permission: "PROJECTS:DELETE", params: (a) => ({ projects_id: a.projectId }) },
  { endpoint: "/api/projects/newNote.php", permission: "PROJECTS:PROJECT_NOTES:CREATE:NOTES", params: (a) => ({ projects_id: a.projectId, projectsNotes_title: "Note by e2e" }) },
  { endpoint: "/api/projects/newPayment.php", permission: "PROJECTS:PROJECT_PAYMENTS:CREATE", params: (a) => ({ formData: formData({ projects_id: a.projectId, payments_amount: "1.00", payments_type: 1, payments_date: "2024-02-01" }) }) },
  { endpoint: "/api/projects/newPayment.php", label: "discount", permission: "PROJECTS:PROJECT_PAYMENTS:CREATE", params: (a) => ({ formData: formData({ projects_id: a.projectId, payments_amount: "1.00", payments_type: 3, payments_date: "2024-02-01", payments_discount: "10" }) }) },
  { endpoint: "/api/projects/deletePayment.php", permission: "PROJECTS:PROJECT_PAYMENTS:DELETE", params: (a) => ({ payments_id: a.paymentId }) },
  { endpoint: "/api/projects/editPayment.php", permission: "PROJECTS:PROJECT_PAYMENTS:CREATE", params: (a) => ({ formData: formData({ payments_id: a.paymentId, payments_amount: "99.00" }) }) },
  { endpoint: "/api/projects/assets/setComment.php", permission: "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMNET_COMMENT", params: (a) => ({ assetsAssignments: [a.assignmentId], assetsAssignments_comment: "Changed by e2e" }) },
  { endpoint: "/api/projects/assets/unassign.php", permission: "PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN", params: (a) => ({ assetsAssignments: [a.assignmentId] }) },
  { endpoint: "/api/projects/crew/edit.php", permission: "PROJECTS:PROJECT_CREW:EDIT", params: (a) => ({ crewAssignments_id: a.crewAssignmentId, crewAssignments_comment: "Changed by e2e" }) },
  { endpoint: "/api/projects/crew/sortRank.php", permission: "PROJECTS:PROJECT_CREW:EDIT:CREW_RANKS", params: (a) => ({ projects_id: a.projectId, order: [a.crewAssignmentId] }) },
  { endpoint: "/api/projects/builder/crew/addRole.php", permission: "PROJECTS:PROJECT_CREW:CREATE", params: (a) => ({ formData: formData({ projects_id: a.projectId, crewAssignments_role: "Role by e2e" }) }), ...withBeta("quote-builder") },
  { endpoint: "/api/projects/crew/crewRoles/apply.php", permission: "PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES", params: (a) => ({ formData: formData({ projectsVacantRoles_id: a.vacantRoleId }) }) },
  { endpoint: "/api/projects/crew/crewRoles/accept.php", permission: "PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT", params: (a) => ({ projectsVacantRolesApplications_id: a.vacancyApplicationId }) },
  { endpoint: "/api/projects/crew/crewRoles/reject.php", permission: "PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT", params: (a) => ({ projectsVacantRolesApplications_id: a.vacancyApplicationId, message: "e2e" }) },
  { endpoint: "/api/projects/changeProjectDeliverDates.php", permission: "PROJECTS:EDIT:DATES", params: (a) => ({ projects_id: a.projectId, projects_dates_deliver_start: "2031-01-01 09:00", projects_dates_deliver_end: "2031-01-05 09:00" }) },
  { endpoint: "/api/projects/changeProjectFinanceDurationMaths.php", permission: "PROJECTS:EDIT:DATES", params: (a) => ({ projects_id: a.projectId, projects_dates_finances_days: 3, projects_dates_finances_weeks: 1 }) },
  { endpoint: "/api/projects/assets/setStatusByTag.php", permission: "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS", params: (a) => ({ projects_id: a.projectId, text: a.assetTag, assetsAssignments_status: a.assignmentStatusId }) },
  { endpoint: "/api/projects/assets/setStatusBarcode.php", permission: "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS", params: (a) => ({ projects_id: a.projectId, text: a.barcodeValue, type: "CODE_128", assetsAssignments_status: a.assignmentStatusId }) },
  { endpoint: "/api/projects/assets/assign.php", permission: "PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN", params: (a) => ({ projects_id: a.projectId, assets_id: a.spareAssetId }) },
  { endpoint: "/api/projects/assets/swap.php", permission: "PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN", params: (a) => ({ assetsAssignments_id: a.assignmentId, assets_id: a.spareAssetId }) },
  { endpoint: "/api/projects/assets/setHidden.php", permission: "PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES", params: (a) => ({ assetsAssignments: [a.assignmentId], assetsAssignments_hidden: 1 }) },
  { endpoint: "/api/projects/assets/setHidden.php", permission: "PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE", params: (a) => ({ assetsAssignments: [a.assignmentId], assetsAssignments_excludedFromTotals: 1 }) },
  { endpoint: "/api/projects/assets/refreshRates.php", permission: "PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE", params: (a) => ({ projects_id: a.projectId }) },
  { endpoint: "/api/projects/assets/setPublishedName.php", permission: "PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES", params: (a) => ({ assetsAssignments: [a.assignmentId], assetsAssignments_publishedName: 1 }) },
  // Quote layout
  ...([
    ["newSection", (a: Tenant) => ({ projects_id: a.projectId, projectsQuoteSections_name: "Section by e2e" })],
    ["editSection", (a: Tenant) => ({ projectsQuoteSections_id: a.quoteSectionId, projectsQuoteSections_name: "Renamed by e2e" })],
    ["deleteSection", (a: Tenant) => ({ projectsQuoteSections_id: a.quoteSectionId })],
    ["newLine", (a: Tenant) => ({ projects_id: a.projectId, projectsQuoteLines_text: "Line by e2e", projectsQuoteLines_price: "5.00" })],
    ["editLine", (a: Tenant) => ({ projectsQuoteLines_id: a.quoteLineId, projectsQuoteLines_text: "Changed by e2e" })],
    ["deleteLine", (a: Tenant) => ({ projectsQuoteLines_id: a.quoteLineId })],
    ["allocate", (a: Tenant) => ({ assetsAssignments: [a.assignmentId], projectsQuoteSections_id: a.quoteSectionId })],
    ["place", (a: Tenant) => ({ projects_id: a.projectId, projectsQuoteSections_id: a.quoteSectionId, items: `asset:${a.assignmentId}` })],
    ["orderSections", (a: Tenant) => ({ projects_id: a.projectId, order: String(a.quoteSectionId) })],
  ] as const).map(([name, params]) => ({ endpoint: `/api/projects/quote/${name}.php`, permission: "PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES", params })),
  ...([
    ["newGroup", (a: Tenant) => ({ projects_id: a.projectId, projectsQuoteGroups_name: "Group by e2e" })],
    ["editGroup", (a: Tenant) => ({ projectsQuoteGroups_id: a.quoteGroupId, projectsQuoteGroups_name: "Renamed by e2e" })],
    ["deleteGroup", (a: Tenant) => ({ projectsQuoteGroups_id: a.quoteGroupId })],
    ["arrange", (a: Tenant) => ({ projects_id: a.projectId, order: `0:${a.quoteSectionId}|${a.quoteGroupId}:` })],
    ["newSection", (a: Tenant) => ({ projectsQuoteGroups_id: a.quoteGroupId, projectsQuoteSections_name: "Section by e2e" })],
    ["newGroupTemplate", (a: Tenant) => ({ projectsQuoteGroups_id: a.quoteGroupId, projectsQuoteGroupTemplates_name: "Template by e2e" })],
    ["deleteGroupTemplate", (a: Tenant) => ({ projectsQuoteGroupTemplates_id: a.quoteGroupTemplateId })],
  ] as const).map(([name, params]) => ({
    endpoint: `/api/projects/builder/${name}.php`, permission: name.endsWith("Template") ? "BUSINESS:BUSINESS_SETTINGS:EDIT" : "PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES", params, ...withBeta("quote-builder"),
  })),
  { endpoint: "/api/projects/builder/addEquipment.php", permission: "PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN", params: (a) => ({ projects_id: a.projectId, assetTypes_id: a.assetTypeId }), ...withBeta("quote-builder") },
  { endpoint: "/api/projects/builder/editDemand.php", permission: "PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN", params: (a) => ({ projectsQuoteDemand_id: a.quoteDemandId, projectsQuoteDemand_quantity: 3 }), ...withBeta("quote-builder") },
  // Assets
  { endpoint: "/api/assets/newAssetFromType.php", permission: "ASSETS:CREATE", params: (a) => ({ formData: formData({ assetTypes_id: a.assetTypeId }) }) },
  { endpoint: "/api/assets/editAsset.php", permission: "ASSETS:EDIT", params: (a) => ({ assets_id: a.assetId, assets_notes: "Changed by e2e" }) },
  { endpoint: "/api/assets/delete.php", permission: "ASSETS:DELETE", params: (a) => ({ assets_id: a.assetId }) },
  { endpoint: "/api/assets/editAssetType.php", permission: "ASSETS:ASSET_TYPES:EDIT", params: (a) => ({ formData: formData({ assetTypes_id: a.assetTypeId, assetTypes_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/assets/barcodes/delete.php", permission: "ASSETS:ASSET_BARCODES:DELETE", params: (a) => ({ barcodes_id: a.barcodeId }) },
  { endpoint: "/api/groups/edit.php", permission: "ASSETS:ASSET_GROUPS:EDIT", params: (a) => ({ formData: formData({ assetGroups_id: a.assetGroupId, assetGroups_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/categories/edit.php", permission: "ASSETS:ASSET_CATEGORIES:EDIT", params: (a) => ({ formData: formData({ assetCategories_id: a.categoryId, assetCategories_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/manufacturer/edit.php", permission: "ASSETS:MANUFACTURERS:EDIT", params: (a) => ({ formData: formData({ manufacturers_id: a.manufacturerId, manufacturers_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/manufacturer/new.php", permission: "ASSETS:MANUFACTURERS:CREATE", params: () => ({ manufacturers_name: "E2E_TENANT_A_SECRET manufacturer by e2e" }) },
  { endpoint: "/api/assets/newAssetType.php", permission: "ASSETS:ASSET_TYPES:CREATE", params: (a) => ({ formData: formData({ assetTypes_name: "E2E_TENANT_A_SECRET type by e2e", manufacturers_id: a.manufacturerId, assetCategories_id: a.categoryId }) }) },
  { endpoint: "/api/groups/new.php", permission: "ASSETS:ASSET_GROUPS:CREATE", params: () => ({ formData: formData({ assetGroups_name: "E2E_TENANT_A_SECRET group by e2e" }) }) },
  { endpoint: "/api/categories/new.php", permission: "ASSETS:ASSET_CATEGORIES:EDIT", params: (a) => ({ formData: formData({ assetCategories_name: "E2E_TENANT_A_SECRET category by e2e", assetCategoriesGroups_id: a.categoryGroupId, assetCategories_rank: 99 }) }) },
  { endpoint: "/api/categories/groups/new.php", permission: "ASSETS:ASSET_CATEGORIES:EDIT", params: () => ({ formData: formData({ assetCategoriesGroups_name: "E2E_TENANT_A_SECRET category group by e2e" }) }) },
  // CMS
  { endpoint: "/api/cms/editPageConfig.php", permission: "CMS:CMS_PAGES:EDIT", params: (a) => ({ formData: formData({ cmsPages_id: a.cmsPageId, cmsPages_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/cms/editPageContent.php", permission: "CMS:CMS_PAGES:EDIT", params: (a) => ({ cmsPages_id: a.cmsPageId, pageData: { cards: [{ content: "<p>Changed by e2e</p>" }] }, changelog: "e2e" }) },
  { endpoint: "/api/cms/editPageRank.php", permission: "CMS:CMS_PAGES:EDIT", params: (a) => ({ order: [a.cmsPageId] }) },
  { endpoint: "/api/cms/setCustomDashboard.php", permission: "CMS:CMS_PAGES:EDIT:CUSTOM_DASHBOARDS", params: (a) => ({ instancePositions_id: a.positions.limited, cmsPages_id: a.cmsPageId }) },
  // Training
  { endpoint: "/api/modules/new.php", permission: "TRAINING:CREATE", params: () => ({ formData: formData({ modules_name: "E2E_TENANT_A_SECRET module by e2e" }) }) },
  { endpoint: "/api/modules/edit.php", permission: "TRAINING:EDIT", params: (a) => ({ formData: formData({ modules_id: a.moduleId, modules_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/modules/steps/new.php", permission: "TRAINING:EDIT", params: (a) => ({ formData: formData({ modules_id: a.moduleId, modulesSteps_name: "Step by e2e", modulesSteps_type: 1, modulesSteps_order: 50, modulesSteps_locked: 0 }) }) },
  { endpoint: "/api/modules/steps/edit.php", permission: "TRAINING:EDIT", params: (a) => ({ formData: formData({ modulesSteps_id: a.moduleStepId, modulesSteps_name: "Renamed by e2e", modulesSteps_content: "Changed by e2e" }) }) },
  { endpoint: "/api/modules/steps/sortRank.php", permission: "TRAINING:EDIT", params: (a) => ({ order: [a.moduleStepId] }) },
  { endpoint: "/api/training/certify.php", permission: "TRAINING:EDIT:CERTIFY_USER", params: (a) => ({ userid: a.users.limited.id, modules_id: a.moduleId, comment: "Certified by e2e" }) },
  { endpoint: "/api/training/revokeAll.php", permission: "TRAINING:EDIT:REVOKE_USER_CERTIFICATION", params: (a) => ({ userid: a.users.limited.id, modules_id: a.moduleId }) },
  // Files
  { endpoint: "/api/file/rename.php", permission: "ASSETS:FILE_ATTACHMENTS:EDIT", params: (a) => ({ s3files_id: a.fileId, s3files_name: "Renamed by e2e" }) },
  { endpoint: "/api/file/delete.php", permission: "ASSETS:FILE_ATTACHMENTS:DELETE", params: (a) => ({ s3files_id: a.fileId }) },
  { endpoint: "/api/file/share.php", permission: "FILES:FILE_ATTACHMENTS:EDIT:SHARING_SETTINGS", params: (a) => ({ s3files_id: a.fileId }) },
  // Business settings
  { endpoint: "/api/instances/editInstance.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ formData: formData({ instances_phone: "01234 567890", instances_config_region: "US" }) }) },
  { endpoint: "/api/instances/editCalendarSettings.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ formData: formData({ defaultView: "timeGridWeek" }) }) },
  { endpoint: "/api/instances/editInstanceDocuments.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ footerText: "Changed by e2e" }) },
  { endpoint: "/api/instances/editInstancePublicSite.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ formData: formData({ enabled: "on" }) }) },
  { endpoint: "/api/instances/dashboardNotice.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ notice: "Changed by e2e" }) },
  { endpoint: "/api/instances/dashboardDefault.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ layout: JSON.stringify([{ widget: "myCalendar", width: "full" }]), instancePositions_id: "" }) },
  { endpoint: "/api/instances/sidebarDefault.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ layout: JSON.stringify({ sections: [{ name: "Mine", items: [{ link: "assets" }] }] }), instancePositions_id: "" }) },
  { endpoint: "/api/instances/betaFeature.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ beta: "quote-builder", mode: "offer", to: "everyone" }), ...withBeta("quote-builder") },
  { endpoint: "/api/instances/editInstanceMfaPolicy.php", permission: "BUSINESS:SETTINGS:EDIT:REQUIRE_MFA", params: () => ({ instances_mfaRequired: 1, instances_mfaRememberDays: 7 }) },
  { endpoint: "/api/instances/editInstanceTrustedDomains.php", permission: "BUSINESS:SETTINGS:EDIT:TRUSTED_DOMAINS", params: (a) => ({ formData: formData({ domains: "example.org", instancePositions_id: a.positions.limited, userInstances_label: "e2e" }) }) },
  { endpoint: "/api/instances/assetAssignmentStatus/new.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ statusName: "E2E_TENANT_A_SECRET status by e2e", statusOrder: 5 }) },
  { endpoint: "/api/instances/assetAssignmentStatus/edit.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: (a) => ({ statusId: a.assignmentStatusId, statusName: "Renamed by e2e" }) },
  { endpoint: "/api/instances/assetAssignmentStatus/delete.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: (a) => ({ statusId: a.unusedAssignmentStatusId }) },
  { endpoint: "/api/instances/assetAssignmentStatus/reorder.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: (a) => ({ order: ["", a.unusedAssignmentStatusId, a.assignmentStatusId] }) },
  { endpoint: "/api/instances/projectStatus/new.php", permission: "PROJECTS:PROJECT_STATUSES:CREATE", params: () => ({ formData: formData({ projectsStatuses_name: "E2E_TENANT_A_SECRET status by e2e", projectsStatuses_description: "e2e", projectsStatuses_foregroundColour: "#000000", projectsStatuses_backgroundColour: "#ffffff", projectsStatuses_rank: 9 }) }) },
  { endpoint: "/api/instances/projectStatus/edit.php", permission: "PROJECTS:PROJECT_STATUSES:EDIT", params: (a) => ({ formData: formData({ projectsStatuses_id: a.projectStatusIds.first, projectsStatuses_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/instances/projectStatus/editPageRank.php", permission: "PROJECTS:PROJECT_STATUSES:EDIT", params: (a) => ({ order: ["", "", a.projectStatusIds.first] }) },
  { endpoint: "/api/instances/projectTypes/new.php", permission: "PROJECTS:PROJECT_TYPES:CREATE", params: () => ({ formData: formData({ projectsTypes_name: "E2E_TENANT_A_SECRET type by e2e" }) }) },
  { endpoint: "/api/instances/projectTypes/edit.php", permission: "PROJECTS:PROJECT_TYPES:EDIT", params: (a) => ({ formData: formData({ projectsTypes_id: a.projectTypeId, projectsTypes_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/instances/projectTypes/starters.php", permission: "PROJECTS:PROJECT_TYPES:CREATE", params: () => ({}) },
  { endpoint: "/api/instances/signupCodes/new.php", permission: "BUSINESS:USER_SIGNUP_CODES:CREATE", params: (a) => ({ formData: formData({ signupCodes_name: `e2e-permission-${Date.now()}`, signupCodes_role: "e2e", instancePositions_id: a.positions.limited }) }) },
  { endpoint: "/api/instances/signupCodes/edit.php", permission: "BUSINESS:USER_SIGNUP_CODES:EDIT", params: (a) => ({ formData: formData({ signupCodes_id: a.signupCodeId, signupCodes_notes: "Changed by e2e" }) }) },
  { endpoint: "/api/instances/archiveUser.php", permission: "BUSINESS:USERS:EDIT:ARCHIVE", params: (a) => ({ userid: a.users.deleted.id }) },
  { endpoint: "/api/instances/removeUser.php", permission: "BUSINESS:USERS:DELETE:REMOVE_FORM_BUSINESS", params: (a) => ({ userid: a.users.deleted.id }) },
  { endpoint: "/api/instances/addUser.php", permission: "BUSINESS:USERS:CREATE:ADD_USER_BY_EMAIL", params: (a) => ({ rolegroup: a.positions.limited, rolename: "e2e", users: [a.users.deleted.id] }) },
  { endpoint: "/api/instances/editUser.php", permission: "BUSINESS:USERS:EDIT:CHANGE_ROLE", params: (a) => ({ userinstanceid: a.deletedMembershipId, position: a.positions.full, label: "e2e" }) },
  { endpoint: "/api/permissions/newInstancePosition.php", permission: "BUSINESS:ROLES_AND_PERMISSIONS:CREATE", params: () => ({ name: "Role by e2e" }) },
  { endpoint: "/api/permissions/instancePermissionsEditor.php", permission: "BUSINESS:ROLES_AND_PERMISSIONS:EDIT", params: (a) => ({ position: a.positions.limited, addpermission: "PROJECTS:DELETE" }) },
  { endpoint: "/api/permissions/deleteInstancePosition.php", permission: "BUSINESS:ROLES_AND_PERMISSIONS:EDIT", params: (a) => ({ position: a.positions.limited, moveTo: a.positions.full }) },
  // Clients
  { endpoint: "/api/clients/new.php", permission: "CLIENTS:CREATE", params: () => ({ clients_name: "New by e2e" }) },
  { endpoint: "/api/clients/edit.php", permission: "CLIENTS:EDIT", params: (a) => ({ formData: formData({ clients_id: a.clientId, clients_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/clients/archive.php", permission: "CLIENTS:EDIT", params: (a) => ({ clients_id: a.clientId }) },
  { endpoint: "/api/clients/brands/new.php", permission: "CLIENTS:EDIT", params: (a) => ({ clients_id: a.clientId, clientsBrands_name: "Brand by e2e" }) },
  { endpoint: "/api/clients/brands/edit.php", permission: "CLIENTS:EDIT", params: (a) => ({ clients_id: a.clientId, clientsBrands_id: a.clientBrandId, clientsBrands_name: "Renamed by e2e" }) },
  { endpoint: "/api/clients/brands/delete.php", permission: "CLIENTS:EDIT", params: (a) => ({ clients_id: a.clientId, clientsBrands_id: a.clientBrandId }) },
  // Purchase orders. More on issuing and revising them in purchase-orders.spec.ts
  { endpoint: "/api/purchaseOrders/new.php", permission: "PURCHASE_ORDERS:CREATE", params: () => ({ purchaseOrders_type: "goods", purchaseOrders_payeeName: "New by e2e" }) },
  { endpoint: "/api/purchaseOrders/edit.php", permission: "PURCHASE_ORDERS:EDIT", params: (a) => ({ purchaseOrders_id: a.purchaseOrderId, purchaseOrders_terms: "Edited by e2e" }) },
  { endpoint: "/api/purchaseOrders/lines.php", permission: "PURCHASE_ORDERS:EDIT", params: (a) => ({ purchaseOrders_id: a.purchaseOrderId, lines: JSON.stringify([{ description: "Line by e2e" }]) }) },
  { endpoint: "/api/purchaseOrders/status.php", permission: "PURCHASE_ORDERS:EDIT", params: (a) => ({ purchaseOrders_id: a.purchaseOrderId, status: "tentative" }) },
  { endpoint: "/api/purchaseOrders/status.php", permission: "PURCHASE_ORDERS:ISSUE", params: (a) => ({ purchaseOrders_id: a.purchaseOrderId, status: "issued" }) },
  { endpoint: "/api/purchaseOrders/createFromLines.php", permission: "PURCHASE_ORDERS:CREATE", params: (a) => ({ projects_id: a.projectId, sources: JSON.stringify([`crew:${a.crewAssignmentId}`]), payee: "Payee by e2e" }) },
  { endpoint: "/api/projects/setMuted.php", permission: "PROJECTS:PROJECT_CREW:EDIT", params: (a) => ({ projects_id: a.projectId, sources: JSON.stringify([`crew:${a.crewAssignmentId}`]), muted: "1" }) },
  { endpoint: "/api/purchaseOrders/receive.php", permission: "PURCHASE_ORDERS:RECEIVE", params: (a) => ({ purchaseOrders_id: a.subrentalOrderId, date: "2026-01-02", lines: JSON.stringify([{ line: a.subrentalLineId, quantity: "1" }]) }) },
  { endpoint: "/api/purchaseOrders/returnToVendor.php", permission: "PURCHASE_ORDERS:RECEIVE", params: (a) => ({ purchaseOrders_id: a.subrentalOrderId, date: "2026-01-02", lines: JSON.stringify([{ line: a.subrentalLineId, quantity: "1" }]) }) },
  { endpoint: "/api/purchaseOrders/reverseReceipt.php", permission: "PURCHASE_ORDERS:RECEIVE", params: (a) => ({ purchaseOrderReceipts_id: a.purchaseOrderReceiptId, reason: "Reversed by e2e" }) },
  { endpoint: "/api/purchaseOrders/addToProject.php", permission: "PURCHASE_ORDERS:EDIT", params: (a) => ({ purchaseOrders_id: a.purchaseOrderId, type: "labor", lines: JSON.stringify([{ id: a.purchaseOrderLineId }]) }) }, // The others it needs are in po-line-to-project.spec.ts
  { endpoint: "/api/purchaseOrders/duplicate.php", permission: "PURCHASE_ORDERS:CREATE", params: (a) => ({ purchaseOrders_id: a.purchaseOrderId }) },
  { endpoint: "/api/purchaseOrders/newTemplate.php", permission: "PURCHASE_ORDERS:CREATE", params: (a) => ({ purchaseOrders_id: a.purchaseOrderId, name: "Template by e2e" }) },
  { endpoint: "/api/purchaseOrders/editTemplate.php", permission: "PURCHASE_ORDERS:EDIT", params: (a) => ({ purchaseOrderTemplates_id: a.purchaseOrderTemplateId, name: "Renamed by e2e" }) },
  { endpoint: "/api/purchaseOrders/deleteTemplate.php", permission: "PURCHASE_ORDERS:EDIT", params: (a) => ({ purchaseOrderTemplates_id: a.purchaseOrderTemplateId }) },
  { endpoint: "/api/purchaseOrders/delete.php", permission: "PURCHASE_ORDERS:DELETE", params: (a) => ({ purchaseOrders_id: a.purchaseOrderId }) },
  // Vendor bills. More on who can do what to them in vendor-bills.spec.ts
  { endpoint: "/api/vendorBills/save.php", permission: "VENDOR_BILLS:CREATE", params: () => ({ payeeName: "New by e2e", number: "New by e2e", date: "2026-01-02", amount: "5", lines: JSON.stringify([{ description: "Expense by e2e" }]) }) },
  { endpoint: "/api/vendorBills/save.php", permission: "VENDOR_BILLS:EDIT", params: (a) => ({ vendorBills_id: a.vendorBillId, number: "Edited by e2e" }) },
  { endpoint: "/api/vendorBills/status.php", permission: "VENDOR_BILLS:EDIT", params: (a) => ({ vendorBills_id: a.vendorBillId, action: "dispute", reason: "By e2e" }) },
  { endpoint: "/api/vendorBills/status.php", permission: "VENDOR_BILLS:APPROVE", params: (a) => ({ vendorBills_id: a.vendorBillId, action: "approve" }) },
  { endpoint: "/api/vendorBills/pay.php", permission: "VENDOR_BILLS:PAY", params: (a) => ({ date: "2026-01-02", amount: "5", bills: JSON.stringify([{ bill: a.approvedBillId, amount: "5" }]) }) },
  { endpoint: "/api/vendorBills/credit.php", permission: "VENDOR_BILLS:PAY", params: () => ({ payeeName: "New by e2e", date: "2026-01-02", amount: "5" }) },
  { endpoint: "/api/vendorBills/applyCredit.php", permission: "VENDOR_BILLS:PAY", params: (a) => ({ vendorPayments_id: a.vendorCreditId, bills: JSON.stringify([{ bill: a.approvedBillId, amount: "5" }]) }) },
  { endpoint: "/api/vendorBills/voidPayment.php", permission: "VENDOR_BILLS:PAY", params: (a) => ({ vendorPayments_id: a.vendorCreditId, reason: "By e2e" }) },
  // Vendors
  { endpoint: "/api/vendors/new.php", permission: "VENDORS:CREATE", params: () => ({ vendors_name: "New by e2e" }) },
  { endpoint: "/api/vendors/edit.php", permission: "VENDORS:EDIT", params: (a) => ({ vendors_id: a.vendorId, vendors_name: "Renamed by e2e" }) },
  { endpoint: "/api/vendors/linkUser.php", permission: "VENDORS:EDIT", params: (a) => ({ vendors_id: a.vendorId, users_userid: a.users.full.id }) },
  { endpoint: "/api/vendors/archive.php", permission: "VENDORS:EDIT", params: (a) => ({ vendors_id: a.vendorId }) },
  { endpoint: "/api/vendors/link.php", permission: "VENDORS:EDIT", params: (a) => ({ vendors_id: a.vendorId, clients_id: a.clientId }) },
  { endpoint: "/api/vendors/copyFromClient.php", permission: "VENDORS:CREATE", params: (a) => ({ clients_id: a.clientId }) },
  { endpoint: "/api/vendors/copyToClient.php", permission: "CLIENTS:CREATE", params: (a) => ({ vendors_id: a.vendorId }) },
  { endpoint: "/api/projects/changeBrand.php", permission: "PROJECTS:EDIT:CLIENT", params: (a) => ({ projects_id: a.projectId, clientsBrands_id: "" }) },
  { endpoint: "/api/projects/changeShipping.php", permission: "PROJECTS:EDIT:CLIENT", params: (a) => ({ projects_id: a.projectId, projects_trackingReference: "" }) },
  { endpoint: "/api/projects/changeBusinessAddress.php", permission: "PROJECTS:EDIT:CLIENT", params: (a) => ({ projects_id: a.projectId, instancesAddresses_id: a.businessAddressId }) },
  // The business's addresses besides its main one
  { endpoint: "/api/instances/crewRates/save.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ crewRates_name: "Role by e2e" }) },
  { endpoint: "/api/instances/crewRates/delete.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: (a) => ({ crewRates_id: a.crewRateId }) },
  { endpoint: "/api/instances/crewRates/sort.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: (a) => ({ order: [a.crewRateId] }) },
  { endpoint: "/api/instances/crewRates/overtime.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ overtime: JSON.stringify({ minimumHours: 4 }) }) },
  { endpoint: "/api/instances/addresses/new.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: () => ({ instancesAddresses_name: "Address by e2e", instancesAddresses_address: "Added by e2e" }) },
  { endpoint: "/api/instances/addresses/edit.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: (a) => ({ instancesAddresses_id: a.businessAddressId, instancesAddresses_name: "Renamed by e2e", instancesAddresses_address: "Changed by e2e" }) },
  { endpoint: "/api/instances/addresses/delete.php", permission: "BUSINESS:BUSINESS_SETTINGS:EDIT", params: (a) => ({ instancesAddresses_id: a.businessAddressId }) },
  // Locations
  { endpoint: "/api/locations/new.php", permission: "LOCATIONS:CREATE", params: () => ({ formData: formData({ locations_name: "New by e2e" }) }) },
  { endpoint: "/api/locations/edit.php", permission: "LOCATIONS:EDIT", params: (a) => ({ formData: formData({ locations_id: a.locationId, locations_name: "Renamed by e2e" }) }) },
  { endpoint: "/api/locations/archive.php", permission: "LOCATIONS:EDIT", params: (a) => ({ locations_id: a.locationId }) },
  // Maintenance
  { endpoint: "/api/maintenance/job/changeName.php", permission: "MAINTENANCE_JOBS:EDIT:NAME", params: (a) => ({ maintenanceJobs_id: a.maintenanceJobId, maintenanceJobs_title: "Renamed by e2e" }) },
  { endpoint: "/api/maintenance/job/changeCost.php", permission: "MAINTENANCE_JOBS:EDIT:COST", params: (a) => ({ maintenanceJobs_id: a.maintenanceJobId, maintenanceJobs_cost: "12.34" }) },
  { endpoint: "/api/maintenance/job/changeDispatchHold.php", permission: "MAINTENANCE_JOBS:EDIT:ASSET_BLOCKS", params: (a) => ({ maintenanceJobs_id: a.maintenanceJobId, maintenanceJobs_dispatchMode: "WARN" }) },
  { endpoint: "/api/assets/holds/save.php", permission: "MAINTENANCE_JOBS:EDIT:ASSET_BLOCKS", params: (a) => ({ assetHolds_id: a.holdId, assetHolds_dispatchMode: "WARN" }) },
  { endpoint: "/api/assets/holds/delete.php", permission: "MAINTENANCE_JOBS:EDIT:ASSET_BLOCKS", params: (a) => ({ assetHolds_id: a.holdId }) },
  { endpoint: "/api/assets/purchaseBatches/save.php", permission: "ASSETS:EDIT", params: (a) => ({ assetsPurchaseBatches_id: a.purchaseBatchId, assetsPurchaseBatches_quantity: 3 }) },
  { endpoint: "/api/assets/purchaseBatches/delete.php", permission: "ASSETS:EDIT", params: (a) => ({ assetsPurchaseBatches_id: a.purchaseBatchId }) },
  // Reports
  { endpoint: "/api/reports/expenses/save.php", permission: "FINANCE:EXPENSES:EDIT", params: () => ({ expenses_date: "2024-02-01", expenses_category: "Added by e2e", expenses_amount: "1.00" }) },
  { endpoint: "/api/reports/liabilities/save.php", permission: "FINANCE:LIABILITIES:EDIT", params: () => ({ liabilities_name: "Added by e2e", liabilities_type: "LOAN", liabilities_amount: "5.00", liabilities_startDate: "2024-01-01" }) },
  { endpoint: "/api/reports/liabilities/delete.php", permission: "FINANCE:LIABILITIES:EDIT", params: (a) => ({ liabilities_id: a.liabilityId }) },
  { endpoint: "/api/reports/liabilities/transaction.php", permission: "FINANCE:LIABILITIES:EDIT", params: (a) => ({ liabilities_id: a.liabilityId, liabilityTransactions_type: "CHARGE", liabilityTransactions_date: "2024-03-01", liabilityTransactions_amount: "1.00" }) },
  { endpoint: "/api/reports/liabilities/deleteTransaction.php", permission: "FINANCE:LIABILITIES:EDIT", params: (a) => ({ liabilityTransactions_id: a.liabilityTransactionId }) },
  { endpoint: "/api/reports/liabilities/asset.php", permission: "FINANCE:LIABILITIES:EDIT", params: (a) => ({ assets_id: a.assetId, liabilities_id: a.liabilityId }) },
  { endpoint: "/api/reports/expenses/delete.php", permission: "FINANCE:EXPENSES:EDIT", params: (a) => ({ expenses_id: a.expenseId }) },
  { endpoint: "/api/maintenance/job/deleteJob.php", permission: "MAINTENANCE_JOBS:DELETE", params: (a) => ({ maintenanceJobs_id: a.maintenanceJobId }) },
  { endpoint: "/api/maintenance/job/sendMessage.php", permission: "MAINTENANCE_JOBS:EDIT:ADD_MESSAGE_TO_JOB", params: (a) => ({ maintenanceJobs_id: a.maintenanceJobId, maintenanceJobsMessages_text: "Message by e2e" }) },
];

// Pages the limited user must get the 404 page for
const refusedPages: { file: string; url: string | ((a: Tenant) => string); permission: string }[] = [
  { file: "project/new.php", url: "/project/new.php", permission: "PROJECTS:CREATE" },
  { file: "project/projectInvoice.php (call sheet)", url: (a) => `/project/projectInvoice.php?id=${a.projectId}&type=callSheet`, permission: "PROJECTS:PROJECT_CREW:VIEW" },
  { file: "project/projectInvoice.php (change order)", url: (a) => `/project/projectInvoice.php?id=${a.projectId}&type=changeOrder`, permission: "PROJECTS:QUOTES:VIEW" },
  { file: "newAsset.php", url: "/newAsset.php", permission: "ASSETS:CREATE" },
  { file: "ledger.php", url: "/ledger.php", permission: "FINANCE:PAYMENTS_LEDGER:VIEW" },
  { file: "receivables.php", url: "/receivables.php", permission: "FINANCE:PAYMENTS_LEDGER:VIEW" },
  { file: "reports/index.php", url: "/reports/", permission: "FINANCE:REPORTS:VIEW" },
  { file: "reports/expenses.php", url: "/reports/expenses.php", permission: "FINANCE:EXPENSES:VIEW" },
  { file: "reports/liabilities.php", url: "/reports/liabilities.php", permission: "FINANCE:LIABILITIES:VIEW" },
  { file: "reports/liability.php", url: (a) => `/reports/liability.php?id=${a.liabilityId}`, permission: "FINANCE:LIABILITIES:VIEW" },
  { file: "reports/report.php?report=liabilities", url: "/reports/report.php?report=liabilities", permission: "FINANCE:LIABILITIES:VIEW" },
  { file: "reports/report.php?report=profit-and-loss", url: "/reports/report.php?report=profit-and-loss", permission: "FINANCE:REPORTS:VIEW" },
  { file: "reports/report.php?report=utilisation", url: "/reports/report.php?report=utilisation", permission: "REPORTS:VIEW" },
  { file: "instances/users.php", url: "/instances/users.php", permission: "BUSINESS:USERS:VIEW:LIST" },
  { file: "instances/settings.php", url: "/instances/settings.php", permission: "BUSINESS:BUSINESS_SETTINGS:VIEW" },
  { file: "instances/permissions.php", url: "/instances/permissions.php", permission: "BUSINESS:ROLES_AND_PERMISSIONS:VIEW" },
  { file: "instances/importAssets.php", url: "/instances/importAssets.php", permission: "ASSETS:IMPORT" },
  { file: "maintenance/barcode.php", url: "/maintenance/barcode.php", permission: "ASSETS:ASSET_BARCODES:VIEW" },
  { file: "maintenance/barcodeGenerator.php", url: "/maintenance/barcodeGenerator.php", permission: "ASSETS:ASSET_BARCODES:VIEW" },
  { file: "maintenance/barcodePrint.php", url: (a) => `/maintenance/barcodePrint.php?ids=${a.assetId}`, permission: "ASSETS:ASSET_BARCODES:VIEW" },
  { file: "location/barcode.php", url: (a) => `/location/barcode.php?location=${a.locationId}`, permission: "LOCATIONS:LOCATION_BARCODES:VIEW" },
  { file: "cms/list.php", url: "/cms/list.php", permission: "CMS:CMS_PAGES:CREATE" },
  { file: "cms/stats.php", url: (a) => `/cms/stats.php?p=${a.cmsPageId}`, permission: "CMS:CMS_PAGES:CREATE" },
  { file: "cms/edit.php", url: (a) => `/cms/edit.php?p=${a.cmsPageId}`, permission: "CMS:CMS_PAGES:EDIT" },
  { file: "cms/log.php", url: (a) => `/cms/log.php?p=${a.cmsPageId}`, permission: "CMS:CMS_PAGES:VIEW:ACCESS_LOG" },
  { file: "cms/customDashboards.php", url: "/cms/customDashboards.php", permission: "CMS:CMS_PAGES:EDIT:CUSTOM_DASHBOARDS" },
  { file: "training/index.php", url: "/training/", permission: "TRAINING:VIEW" },
  { file: "instances/reprocessImages.php", url: "/instances/reprocessImages.php", permission: "ASSETS:FILE_ATTACHMENTS:DELETE" },
  ...[
    ["instances/calendarSettings.php", "BUSINESS:BUSINESS_SETTINGS:VIEW"], ["instances/configuration/asset-status.php", "BUSINESS:BUSINESS_SETTINGS:VIEW"],
    ["instances/configuration/barcodes.php", "BUSINESS:BUSINESS_SETTINGS:VIEW"], ["instances/configuration/invoices.php", "BUSINESS:BUSINESS_SETTINGS:VIEW"],
    ["instances/configuration/finance.php", "BUSINESS:BUSINESS_SETTINGS:VIEW"], ["instances/configuration/rate-card.php", "BUSINESS:BUSINESS_SETTINGS:VIEW"], ["instances/security.php", "BUSINESS:BUSINESS_SETTINGS:VIEW"],
    ["instances/configuration/logo.php", "BUSINESS:BUSINESS_SETTINGS:VIEW"], ["instances/public.php", "BUSINESS:BUSINESS_SETTINGS:VIEW"],
    ["instances/stats.php", "BUSINESS:BUSINESS_STATS:VIEW"], ["instances/trustedDomains.php", "BUSINESS:SETTINGS:EDIT:TRUSTED_DOMAINS"],
    ["instances/customCategories.php", "ASSETS:ASSET_CATEGORIES:VIEW"], ["instances/projectStatuses.php", "PROJECTS:PROJECT_STATUSES:VIEW"],
    ["instances/projectTypes.php", "PROJECTS:PROJECT_TYPES:VIEW"], ["instances/signupCodes.php", "BUSINESS:USER_SIGNUP_CODES:VIEW"],
  ].map(([file, permission]) => ({ file, url: `/${file}`, permission })),
  { file: "instances/projectStatusEdit.php", url: "/instances/projectStatusEdit.php", permission: "PROJECTS:PROJECT_STATUSES:CREATE" },
  { file: "instances/projectStatusEdit.php?id=", url: (a) => `/instances/projectStatusEdit.php?id=${a.projectStatusIds.first}`, permission: "PROJECTS:PROJECT_STATUSES:EDIT" },
  { file: "instances/projectTypeEdit.php", url: "/instances/projectTypeEdit.php", permission: "PROJECTS:PROJECT_TYPES:CREATE" },
  { file: "instances/projectTypeEdit.php?id=", url: (a) => `/instances/projectTypeEdit.php?id=${a.projectTypeId}`, permission: "PROJECTS:PROJECT_TYPES:EDIT" },
  { file: "vendors.php", url: "/vendors.php", permission: "VENDORS:VIEW" },
  { file: "vendor.php", url: (a) => `/vendor.php?id=${a.vendorId}`, permission: "VENDORS:VIEW" },
  { file: "purchaseOrders.php", url: "/purchaseOrders.php", permission: "PURCHASE_ORDERS:VIEW" },
  { file: "purchaseOrder.php", url: "/purchaseOrder.php", permission: "PURCHASE_ORDERS:CREATE" },
  { file: "purchaseOrder.php", url: (a) => `/purchaseOrder.php?id=${a.purchaseOrderId}`, permission: "PURCHASE_ORDERS:VIEW" },
  { file: "purchaseOrderPdf.php", url: (a) => `/purchaseOrderPdf.php?id=${a.purchaseOrderId}&preview=1`, permission: "PURCHASE_ORDERS:VIEW" },
  { file: "vendorBills.php", url: "/vendorBills.php", permission: "VENDOR_BILLS:VIEW" },
  { file: "vendorBill.php", url: "/vendorBill.php", permission: "VENDOR_BILLS:CREATE" },
  { file: "vendorBill.php", url: (a) => `/vendorBill.php?id=${a.vendorBillId}`, permission: "VENDOR_BILLS:VIEW" },
  { file: "payables.php", url: "/payables.php", permission: "VENDOR_BILLS:VIEW" },
  { file: "vendorBillsExport.php", url: "/vendorBillsExport.php?type=bills", permission: "VENDOR_BILLS:VIEW" },
  { file: "reports/accounting.php", url: "/reports/accounting.php", permission: "FINANCE:REPORTS:VIEW" },
  ...["budget-vs-actual", "vendor-spend", "1099-candidates"].map((report) => ({ file: `reports/report.php?report=${report}`, url: `/reports/report.php?report=${report}`, permission: "FINANCE:REPORTS:VIEW" })),
  { file: "project/crew/vacancies.php", url: "/project/crew/vacancies.php", permission: "PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES" },
];
const NOT_FOUND = "Oops! Page not found.";

const maybeFixme = (fixme: string | undefined) => (fixme ? test.fixme : test);

test.describe("a user without the permission", () => {
  for (const c of writeCases) {
    maybeFixme(c.fixme)(`is refused ${c.endpoint}${c.label ? ` ${c.label}` : ""} (${c.permission})`, async ({ asA, asLimitedA, tenants: { a } }) => {
      c.before?.(a);
      const before = snapshot(a.instanceId);
      const response = await asLimitedA.api(c.endpoint, c.params(a));
      expect(succeeded(response), response.body.slice(0, 500)).toBe(false);
      expect(snapshot(a.instanceId)).toEqual(before);

      const control = await asA.api(c.endpoint, c.params(a));
      expect(snapshot(a.instanceId), `control: the full-access user can\n${control.body.slice(0, 500)}`).not.toEqual(before);
      c.after?.();
      seedTenants();
    });
  }

  for (const c of refusedPages) {
    test(`gets the 404 page for ${c.file} (${c.permission})`, async ({ asA, asLimitedA, tenants: { a } }) => {
      const url = typeof c.url === "string" ? c.url : c.url(a);
      expect(mentions(await asLimitedA.page(url), NOT_FOUND)).toBe(true);
      expect(mentions(await asA.page(url), NOT_FOUND), "control: the full-access user can").toBe(false);
    });
  }
});

test.describe("a user with only view permissions", () => {
  test("can view projects (PROJECTS:VIEW)", async ({ asLimitedA, tenants: { a } }) => {
    expect(mentions(await asLimitedA.api("/api/projects/data.php", { id: a.projectId }), `${a.marker} project description`)).toBe(true);
    expect(mentions(await asLimitedA.page(`/project/?id=${a.projectId}`), `${a.marker} project description`)).toBe(true);
  });

  test("can view maintenance jobs (MAINTENANCE_JOBS:VIEW)", async ({ asLimitedA, tenants: { a } }) => {
    expect(mentions(await asLimitedA.page(`/maintenance/job.php?id=${a.maintenanceJobId}`), `${a.marker} maintenance job`)).toBe(true);
  });

  test("can view a client's event brands, but not change them (CLIENTS:VIEW)", async ({ asA, asLimitedA, tenants: { a } }) => {
    expect(mentions(await asLimitedA.api("/api/clients/brands/list.php", { clients_id: a.clientId }), `${a.marker} brand`)).toBe(true);
    const page = await asLimitedA.page(`/client.php?id=${a.clientId}`);
    expect(mentions(page, `${a.marker} brand`)).toBe(true);
    expect(mentions(page, "brandEditButton")).toBe(false);
    expect(mentions(await asA.page(`/client.php?id=${a.clientId}`), "brandEditButton"), "control: the full-access user can").toBe(true);
  });
});

test.describe("quotes and payments have their own permissions", () => {
  const VIEW = "PROJECTS:QUOTES:VIEW", ACCEPT = "PROJECTS:QUOTES:ACCEPT", PAYMENTS = "PROJECTS:PROJECT_PAYMENTS:VIEW", CREATE = "PROJECTS:PROJECT_PAYMENTS:CREATE";
  const cases: { has: string[]; quotes?: true; invoices?: true; accepts?: true; bills?: true; editsImported?: true }[] = [
    { has: [] },
    { has: [VIEW], quotes: true },
    { has: [VIEW, ACCEPT], quotes: true, accepts: true },
    { has: [PAYMENTS, CREATE], invoices: true, bills: true },
    { has: [PAYMENTS, CREATE, VIEW], quotes: true, invoices: true, bills: true },
    { has: [PAYMENTS, CREATE, VIEW, ACCEPT], quotes: true, invoices: true, accepts: true, bills: true, editsImported: true },
  ];
  for (const c of cases) {
    test(`with ${c.has.join(", ") || "none of them"}`, async ({ asLimitedA, tenants: { a, b } }) => {
      dbQuery("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [["PROJECTS:VIEW", ...c.has].join(","), a.positions.limited]);
      try {
        // Finding them, on the Documents page and from the top bar
        for (const [number, printed, sees] of [[9000001, "Q-9000001", c.quotes], [9000002, "INV-9000002", c.invoices]] as const) {
          expect(mentions(await asLimitedA.page(`/documents.php?q=${number}`), `text-nowrap">${printed}<`), printed).toBe(!!sees);
          const found = await asLimitedA.api("/api/search/search.php", { term: number }, "GET");
          expect(found.json.response.documents.results.map((result: any) => result.printed), printed).toEqual(sees ? [printed] : []);
        }

        // On the project
        const page = (await asLimitedA.page(`/project/?id=${a.projectId}`)).body;
        expect(page.includes(`data-document="${a.quoteDocumentId}"`)).toBe(!!c.quotes);
        expect(page.slice(0, page.indexOf('id="log-view"')).includes("Q-9000001"), "anywhere but in the log of who did what").toBe(!!c.quotes);
        expect(page.slice(page.indexOf('id="pdfGenerateModal"')).includes("Q-9000001")).toBe(!!c.quotes);
        expect(page.includes('class="btn btn-link btn-sm p-0 mr-2 documentAccept"')).toBe(!!c.accepts);
        expect(page.includes('id="payments-view"') && page.includes('id="newPaymentModal"')).toBe(!!c.bills);
        expect(succeeded(await asLimitedA.api("/api/projects/documents/compare.php", { projects_id: a.projectId, from: a.quoteDocumentId, to: "current" }))).toBe(!!c.quotes);
        expect(mentions(await asLimitedA.page(`/project/projectInvoice.php?id=${a.projectId}&type=changeOrder`), NOT_FOUND)).toBe(!c.quotes);

        // Accepting one, but never another business's
        const setStatus = (id: number) => asLimitedA.api("/api/projects/documents/setStatus.php", { documents_id: id, status: "accepted", date: "2030-01-05", name: "Accepted by e2e" });
        const others = snapshot(b.instanceId);
        expect(succeeded(await setStatus(b.quoteDocumentId))).toBe(false);
        expect(snapshot(b.instanceId)).toEqual(others);
        expect(succeeded(await setStatus(a.quoteDocumentId))).toBe(!!c.accepts);
        expect(dbQuery("SELECT documents_status status FROM documents WHERE documents_id = ?", [a.quoteDocumentId])).toEqual([{ status: c.accepts ? "accepted" : null }]);

        // What an imported quote says includes whether it was accepted, so editing one needs both
        expect(succeeded(await asLimitedA.api("/api/projects/documents/saveImported.php", { documents_id: a.importedQuoteId, date: "2020-02-01", total: "5.00", status: "accepted", acceptedDate: "2020-02-02", acceptedName: "E2E" }))).toBe(!!c.editsImported);
        expect(succeeded(await asLimitedA.api("/api/projects/documents/imported.php", { documents_id: a.importedQuoteId }))).toBe(!!c.editsImported);

        dbQuery("UPDATE instancePositions SET instancePositions_actions = CONCAT(instancePositions_actions, ',PROJECTS:PROJECT_PAYMENTS:DELETE') WHERE instancePositions_id = ?", [a.positions.limited]);
        expect(succeeded(await asLimitedA.api("/api/projects/documents/deleteImported.php", { documents_id: a.importedQuoteId }))).toBe(!!(c.quotes && c.invoices));

        // Invoices stay with payments
        expect(succeeded(await asLimitedA.api("/api/projects/documents/invoiceChoices.php", { projects_id: a.projectId }))).toBe(!!c.bills);
        expect(succeeded(await asLimitedA.api("/api/projects/documents/setInvoiceStatus.php", { documents_id: a.invoiceDocumentId, status: "draft" }))).toBe(!!c.bills);
      } finally {
        seedTenants();
      }
    });
  }
});

test.describe("reprocessing pictures", () => {
  test("needs permission to delete files and to add them to the record (ASSETS:FILE_ATTACHMENTS:DELETE, ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:CREATE)", async ({ asA, asLimitedA, tenants: { a } }) => {
    const s3 = await startFakeS3();
    // A 1x1 PNG attached to the asset type, and a newer one to put in its place
    const png = Buffer.from("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==", "base64");
    const store = (name: string, uploaded: string, userId: number) => {
      s3.objects.set(`uploads/E2E-PERMISSIONS/${name}.png`, png);
      dbQuery(`INSERT INTO s3files (instances_id, s3files_path, s3files_name, s3files_filename, s3files_extension, s3files_original_name, s3files_meta_size, s3files_meta_public,
        s3files_meta_type, s3files_meta_subType, s3files_meta_uploaded, users_userid, s3files_meta_physicallyStored) VALUES (?, 'uploads/E2E-PERMISSIONS', ?, ?, 'png', ?, ?, 0, 2, ?, ?, ?, 1)`,
      [a.instanceId, name, name, `${name}.png`, png.length, a.assetTypeId, uploaded, userId]);
      return dbQuery<{ id: number }>("SELECT s3files_id AS id FROM s3files WHERE s3files_filename = ?", [name])[0].id;
    };
    try {
      const stamp = Date.now();
      const original = store(`e2e-permissions-original-${stamp}`, "2020-01-01 10:00:00", a.users.full.id);
      const limitedReplacement = store(`e2e-permissions-limited-${stamp}`, "2030-01-01 10:00:00", a.users.limited.id);
      const fullReplacement = store(`e2e-permissions-full-${stamp}`, "2030-01-01 10:00:00", a.users.full.id);
      const retired = () => dbQuery<{ d: string | null }>("SELECT s3files_meta_deleteOn AS d FROM s3files WHERE s3files_id = ?", [original])[0].d !== null;

      expect((await asLimitedA.request.get(`/api/file/original.php?s3files_id=${original}`)).status()).not.toBe(200);
      expect((await asA.request.get(`/api/file/original.php?s3files_id=${original}`)).status(), "control: the full-access user can").toBe(200);
      expect(succeeded(await asLimitedA.api("/api/file/dimensions.php", { s3files_ids: [original] }))).toBe(false);
      expect((await asA.api("/api/file/dimensions.php", { s3files_ids: [original] })).json.response.dimensions, "control").toEqual({ [original]: { width: 1, height: 1 } });
      expect(succeeded(await asLimitedA.api("/api/file/replace.php", { s3files_id: original, replacement: limitedReplacement }))).toBe(false);
      expect(retired()).toBe(false);
      expect(succeeded(await asA.api("/api/file/replace.php", { s3files_id: original, replacement: fullReplacement })), "control").toBe(true);
      expect(retired()).toBe(true);

      // The page and the button aren't offered either
      expect(mentions(await asLimitedA.page(`/asset.php?id=${a.assetTypeId}`), "reprocessImage")).toBe(false);
      expect(mentions(await asLimitedA.page("/instances/navigation.php"), "reprocessImages.php")).toBe(false);
      expect(mentions(await asA.page("/instances/navigation.php"), "reprocessImages.php"), "control").toBe(true);
    } finally {
      await s3.stop();
      dbQuery("DELETE FROM s3files WHERE s3files_name LIKE 'e2e-permissions-%'");
    }
  });
});
