/**
 * phpMyFAQ admin backend code
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne
 * @copyright 2019-2026 phpMyFAQ Team
 * @license   http://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2019-12-20
 */

import {
  fetchContentHealth,
  fetchPopularSearches,
  fetchRecentNews,
  getLatestVersion,
  renderVisitorCharts,
  renderTopTenCharts,
  handleVerificationModal,
} from './dashboard';
import { handleDashboardLayout } from './dashboard-layout';
import {
  handleClearRatings,
  handleClearContentGaps,
  handleCreateReport,
  handleDeleteAdminLog,
  handleExportAdminLog,
  handleStatistics,
  handleTruncateSearchTerms,
  handleVerifyAdminLog,
} from './statistics';
import {
  handleConfiguration,
  handleInstances,
  handleStopWords,
  handleBackup,
  handleJobs,
  handleElasticsearch,
  handleCheckForUpdates,
  handleLdap,
  handleOAuth2,
  handleSaveConfiguration,
  handleFormEdit,
  handleFormTranslations,
  handleOpenSearch,
  handlePlugins,
} from './configuration';
import {
  handleAttachmentUploads,
  handleAttachmentDragAndDrop,
  handleCategories,
  handleCategoryOverview,
  handleDeleteAttachments,
  handleDeleteComments,
  handleFaqForm,
  handleFaqCategoryTree,
  handleFaqOverview,
  handleMarkdownForm,
  handleFileFilter,
  handleOpenQuestions,
  handleTags,
  renderEditor,
  handleStickyFaqs,
  handleCategoryDelete,
  handleUploadCSVForm,
  handleDeleteGlossary,
  handleAddGlossary,
  onOpenUpdateGlossaryModal,
  handleUpdateGlossary,
  handleAddNews,
  handleNews,
  handleEditNews,
  handleAddPage,
  handlePages,
  handleEditPage,
  handleTranslatePage,
  handleSaveFaqData,
  handleFaqTemplates,
  handleFaqTemplateForm,
  handleFaqTemplatePicker,
  handleSaveShortcut,
  handleDirtyState,
  handleCharacterCounters,
  handleUpdateQuestion,
  handleRefreshAttachments,
  handleToggleVisibility,
  handleReopenQuestion,
  handleResetCategoryImage,
  handleResetButton,
  handleDeleteFaqEditorModal,
  handleFaqTranslate,
  handleCategoryTranslate,
  handleFleschReadingEase,
  handleDeleteFaqModal,
} from './content';
import { handleApiKeys, handleUserList, handleUsers } from './user';
import { handleGroups } from './group';
import { handleLoginForm, handlePasswordStrength, handlePasswordToggle } from '../../../assets/src/utils';
import { handleSessionTimeout, initializeTooltips, sidebarToggle } from './utils';
import { initThemeSwitcher } from '../../../assets/src/utils/theme-switcher';
import { initFontSizeSwitcher } from '../../../assets/src/utils/font-size-switcher';
import { initDeclarativeActions } from '../../../assets/src/utils/declarative-actions';

document.addEventListener('DOMContentLoaded', async (): Promise<void> => {
  'use strict';

  // Theme switcher
  initThemeSwitcher();

  // Font size switcher
  initFontSizeSwitcher();

  // Behaviours declared in the markup, replacing the inline event handlers the CSP no longer allows
  initDeclarativeActions();

  // Session timeout
  handleSessionTimeout();

  // Login
  handlePasswordToggle();
  handlePasswordStrength();
  handleLoginForm();

  // Sidebar
  sidebarToggle();

  // Dashboard — run concurrently; allSettled so one failed remote call cannot block the rest
  const dashboardTasks = [
    'renderVisitorCharts',
    'renderTopTenCharts',
    'getLatestVersion',
    'handleVerificationModal',
    'fetchRecentNews',
    'fetchContentHealth',
    'fetchPopularSearches',
    'handleDashboardLayout',
  ];
  const dashboardResults = await Promise.allSettled([
    renderVisitorCharts(),
    renderTopTenCharts(),
    getLatestVersion(),
    handleVerificationModal(),
    fetchRecentNews(),
    fetchContentHealth(),
    fetchPopularSearches(),
    handleDashboardLayout(),
  ]);
  // Surface failures without blocking — each task is independent
  dashboardResults.forEach((result, index) => {
    if (result.status === 'rejected') {
      console.error('Dashboard init task failed: ', dashboardTasks[index], result.reason);
    }
  });

  // User → User Management
  await handleUsers();
  handleUserList();
  await handleApiKeys();

  // Group → Group Management
  await handleGroups();

  // Content → Categories
  handleCategories();
  handleCategoryOverview();
  handleResetCategoryImage();
  handleCategoryTranslate();
  await handleCategoryDelete();

  // Content → add/edit FAQs
  renderEditor();
  handleFaqForm();
  handleFaqCategoryTree();
  handleFaqTranslate();
  handleMarkdownForm();
  handleFaqTemplatePicker();

  // Content → FAQ templates
  handleFaqTemplates();
  handleFaqTemplateForm();
  handleAttachmentUploads();
  handleAttachmentDragAndDrop();
  handleFileFilter();
  handleSaveFaqData();
  handleSaveShortcut();
  handleDirtyState();
  handleCharacterCounters();
  handleUpdateQuestion();
  handleDeleteFaqEditorModal();
  handleResetButton();
  handleFleschReadingEase();
  await handleFaqOverview();
  handleDeleteFaqModal();

  // Content → Comments
  handleDeleteComments();

  // Content → Open questions
  handleOpenQuestions();
  handleToggleVisibility();
  handleReopenQuestion();

  // Content → Attachments
  handleDeleteAttachments();
  handleRefreshAttachments();

  // Content → Glossary
  handleDeleteGlossary();
  handleAddGlossary();
  onOpenUpdateGlossaryModal();
  handleUpdateGlossary();

  // Content → Tags
  handleTags();

  // Content → Sticky FAQs
  handleStickyFaqs();

  // Statistics
  handleDeleteAdminLog();
  handleExportAdminLog();
  await handleVerifyAdminLog();
  handleStatistics();
  handleCreateReport();
  handleTruncateSearchTerms();
  handleClearContentGaps();
  handleClearRatings();

  // Configuration → FAQ configuration
  await handleConfiguration();
  await handleSaveConfiguration();

  // Configuration → Instance
  handleInstances();

  // Configuration → Plugins
  handlePlugins();

  // Configuration → Stop Words
  handleStopWords();

  // Backup
  handleBackup();

  // Background jobs
  handleJobs();

  // Configuration → OAuth 2.0 clients and scopes
  handleOAuth2();

  // Configuration → Online Update
  handleCheckForUpdates();

  // Configuration → Elasticsearch / OpenSearch / LDAP configuration
  await handleElasticsearch();
  await handleLdap();
  await handleOpenSearch();

  // Import & Export → Import Records
  await handleUploadCSVForm();

  // Statistics → User-tracking

  handleFormEdit();
  handleFormTranslations();

  // News
  handleAddNews();
  handleNews();
  handleEditNews();

  // Custom Pages
  handleAddPage();
  handlePages();
  handleEditPage();
  handleTranslatePage();

  // Initialize tooltips everywhere
  initializeTooltips();
});
