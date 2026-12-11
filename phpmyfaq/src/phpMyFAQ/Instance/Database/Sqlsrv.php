<?php

/**
 * The phpMyFAQ instances database class with CREATE TABLE statements for MS SQL Server.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2015-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2015-04-06
 */

declare(strict_types=1);

namespace phpMyFAQ\Instance\Database;

use phpMyFAQ\Configuration;
use phpMyFAQ\Instance\Database;

/**
 * Class Sqlsrv
 *
 * @package phpMyFAQ\Instance\Database
 * @deprecated Use PDO instead. Will be removed in the v5.0 release.
 */
class Sqlsrv extends Database implements DriverInterface
{
    /** @var string[] */
    private array $createTableStatements = [
        'faqadminlog' => 'CREATE TABLE %sfaqadminlog (
            id INTEGER NOT NULL,
            time INTEGER NOT NULL,
            usr INTEGER NOT NULL,
            text NVARCHAR(4000) NOT NULL,
            hash VARCHAR(64) NULL,
            previous_hash VARCHAR(64) NULL,
            ip NVARCHAR(64) NOT NULL,
            PRIMARY KEY (id))',
        'faqattachment' => 'CREATE TABLE %sfaqattachment (
            id INTEGER NOT NULL,
            record_id INTEGER NOT NULL,
            record_lang NVARCHAR(5) NOT NULL,
            real_hash CHAR(32) NOT NULL,
            virtual_hash CHAR(32) NOT NULL,
            password_hash CHAR(40) NULL,
            filename NVARCHAR(255) NOT NULL,
            filesize INTEGER NOT NULL,
            encrypted INTEGER NOT NULL DEFAULT 0,
            mime_type NVARCHAR(255) NULL,
            PRIMARY KEY (id))',
        'faqattachment_file' => 'CREATE TABLE %sfaqattachment_file (
            virtual_hash CHAR(32) NOT NULL,
            contents NVARCHAR(MAX) NOT NULL,
            PRIMARY KEY (virtual_hash))',
        'faqbackup' => 'CREATE TABLE %sfaqbackup (
            id INTEGER NOT NULL,
            filename VARCHAR(255) NOT NULL,
            authkey VARCHAR(255) NOT NULL,
            authcode VARCHAR(255) NOT NULL,
            created DATETIME NOT NULL,
            PRIMARY KEY (id))',
        'faqbookmarks' => 'CREATE TABLE %sfaqbookmarks (
            userid INTEGER DEFAULT NULL,
            faqid INTEGER DEFAULT NULL)',
        'faqcaptcha' => 'CREATE TABLE %sfaqcaptcha (
            id NVARCHAR(6) NOT NULL,
            useragent NVARCHAR(255) NOT NULL,
            language NVARCHAR(5) NOT NULL,
            ip NVARCHAR(64) NOT NULL,
            captcha_time INTEGER NOT NULL,
            PRIMARY KEY (id))',
        'faqcategories' => 'CREATE TABLE %sfaqcategories (
            id INTEGER NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            parent_id INTEGER NOT NULL,
            name NVARCHAR(255) NOT NULL,
            description NVARCHAR(255) DEFAULT NULL,
            user_id INTEGER NOT NULL,
            group_id INTEGER NOT NULL DEFAULT -1,
            active INTEGER NULL DEFAULT 1,
            image NVARCHAR(255) DEFAULT NULL,
            show_home SMALLINT DEFAULT NULL,
            PRIMARY KEY (id, lang))',
        'faqcategoryrelations' => 'CREATE TABLE %sfaqcategoryrelations (
            category_id INTEGER NOT NULL,
            category_lang NVARCHAR(5) NOT NULL,
            record_id INTEGER NOT NULL,
            record_lang NVARCHAR(5) NOT NULL,
            PRIMARY KEY (category_id, category_lang, record_id, record_lang))',
        'faqcategoryrelations_idx' => 'CREATE INDEX idx_records ON %sfaqcategoryrelations (record_id, record_lang)',
        'faqcategory_group' => 'CREATE TABLE %sfaqcategory_group (
            category_id INTEGER NOT NULL,
            group_id INTEGER NOT NULL,
            PRIMARY KEY (category_id, group_id))',
        'faqcategory_news' => 'CREATE TABLE %sfaqcategory_news (
            category_id INTEGER NOT NULL,
            news_id INTEGER NOT NULL,
            PRIMARY KEY (category_id, news_id))',
        'faqcategory_order' => 'CREATE TABLE %sfaqcategory_order (
            category_id INTEGER NOT NULL,
            parent_id INTEGER DEFAULT NULL,
            position INTEGER NOT NULL,
            PRIMARY KEY (category_id))',
        'faqcategory_user' => 'CREATE TABLE %sfaqcategory_user (
            category_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            PRIMARY KEY (category_id, user_id))',
        'faqchanges' => 'CREATE TABLE %sfaqchanges (
            id INTEGER NOT NULL,
            beitrag SMALLINT NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            revision_id INTEGER NOT NULL DEFAULT 0,
            usr INTEGER NOT NULL ,
            datum INTEGER NOT NULL,
            what NVARCHAR(MAX) DEFAULT NULL,
            PRIMARY KEY (id, lang))',
        'faqcomments' => 'CREATE TABLE %sfaqcomments (
            id_comment INTEGER NOT NULL,
            id INTEGER NOT NULL,
            type NVARCHAR(10) NOT NULL,
            usr NVARCHAR(255) NOT NULL,
            email NVARCHAR(255) NOT NULL,
            comment NVARCHAR(MAX) NOT NULL,
            datum NVARCHAR(64) NOT NULL,
            helped NVARCHAR(MAX) DEFAULT NULL,
            PRIMARY KEY (id_comment))',
        'faqconfig' => 'CREATE TABLE %sfaqconfig (
            config_name NVARCHAR(255) NOT NULL default \'\',
            config_value NVARCHAR(MAX) DEFAULT NULL,
            PRIMARY KEY (config_name))',
        'faqdata' => 'CREATE TABLE %sfaqdata (
            id INTEGER NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            solution_id INTEGER NOT NULL,
            revision_id INTEGER NOT NULL DEFAULT 0,
            status NVARCHAR(12) NOT NULL DEFAULT \'draft\',
            sticky INTEGER NOT NULL,
            keywords NVARCHAR(MAX) DEFAULT NULL,
            thema NVARCHAR(MAX) NOT NULL,
            content NVARCHAR(MAX) DEFAULT NULL,
            author NVARCHAR(255) NOT NULL,
            email NVARCHAR(255) NOT NULL,
            comment char(1) default \'y\',
            updated NVARCHAR(15) NOT NULL,
            date_start NVARCHAR(14) NOT NULL DEFAULT \'00000000000000\',
            date_end NVARCHAR(14) NOT NULL DEFAULT \'99991231235959\',
            created DATETIME DEFAULT CURRENT_TIMESTAMP,
            notes NVARCHAR(MAX) DEFAULT NULL,
            sticky_order INTEGER DEFAULT NULL,
            PRIMARY KEY (id, lang))',
        'faqdata_revisions' => 'CREATE TABLE %sfaqdata_revisions (
            id INTEGER NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            solution_id INTEGER NOT NULL,
            revision_id INTEGER NOT NULL DEFAULT 0,
            status NVARCHAR(12) NOT NULL DEFAULT \'draft\',
            sticky INTEGER NOT NULL,
            keywords NVARCHAR(MAX) DEFAULT NULL,
            thema NVARCHAR(MAX) NOT NULL,
            content NVARCHAR(MAX) DEFAULT NULL,
            author NVARCHAR(255) NOT NULL,
            email NVARCHAR(255) NOT NULL,
            comment char(1) default \'y\',
            updated NVARCHAR(15) NOT NULL,
            date_start NVARCHAR(14) NOT NULL DEFAULT \'00000000000000\',
            date_end NVARCHAR(14) NOT NULL DEFAULT \'99991231235959\',
            created DATETIME DEFAULT CURRENT_TIMESTAMP,
            notes NVARCHAR(MAX) DEFAULT NULL,
            sticky_order INTEGER DEFAULT NULL,
            PRIMARY KEY (id, lang, solution_id, revision_id))',
        'faqdata_group' => 'CREATE TABLE %sfaqdata_group (
            record_id INTEGER NOT NULL,
            group_id INTEGER NOT NULL,
            PRIMARY KEY (record_id, group_id))',
        'faqdata_tags' => 'CREATE TABLE %sfaqdata_tags (
            record_id INTEGER NOT NULL,
            tagging_id INTEGER NOT NULL,
            PRIMARY KEY (record_id, tagging_id))',
        'faqdata_user' => 'CREATE TABLE %sfaqdata_user (
            record_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            PRIMARY KEY (record_id, user_id))',
        'faqforms' => 'CREATE TABLE %sfaqforms (
            form_id INTEGER NOT NULL,
            input_id INTEGER NOT NULL,
            input_type NVARCHAR(1000) NOT NULL,
            input_label NVARCHAR(500) NOT NULL,
            input_active INTEGER NOT NULL,
            input_required INTEGER NOT NULL,
            input_lang NVARCHAR(11) NOT NULL)',
        'faqglossary' => 'CREATE TABLE %sfaqglossary (
            id INTEGER NOT NULL ,
            lang NVARCHAR(5) NOT NULL ,
            item NVARCHAR(255) NOT NULL ,
            definition NVARCHAR(MAX) NOT NULL,
            PRIMARY KEY (id, lang))',
        'faqgroup' => 'CREATE TABLE %sfaqgroup (
            group_id INTEGER NOT NULL,
            name NVARCHAR(25) NULL,
            description NVARCHAR(MAX) NULL,
            auto_join INTEGER NULL,
            PRIMARY KEY(group_id))',
        'faqgroup_idx' => 'CREATE UNIQUE INDEX idx_name ON %sfaqgroup (name)',
        'faqgroup_right' => 'CREATE TABLE %sfaqgroup_right (
            group_id INTEGER NOT NULL,
            right_id INTEGER NOT NULL,
            PRIMARY KEY(group_id, right_id))',
        'faqinstances' => 'CREATE TABLE %sfaqinstances (
            id INT NOT NULL,
            url NVARCHAR(255) NOT NULL,
            instance NVARCHAR(255) NOT NULL,
            comment NVARCHAR(MAX) NULL,
            created DATETIME NOT NULL,
            modified DATETIME NOT NULL,
            PRIMARY KEY (id))',
        'faqinstances_config' => 'CREATE TABLE %sfaqinstances_config (
            instance_id INT NOT NULL,
            config_name NVARCHAR(255) NOT NULL default \'\',
            config_value NVARCHAR(255) DEFAULT NULL,
            PRIMARY KEY (instance_id, config_name))',
        'faqnews' => 'CREATE TABLE %sfaqnews (
            id INTEGER NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            header NVARCHAR(255) NOT NULL,
            artikel NVARCHAR(MAX) NOT NULL,
            datum NVARCHAR(14) NOT NULL,
            author_name  NVARCHAR(255) NULL,
            author_email NVARCHAR(255) NULL,
            active char(1) default \'y\',
            comment char(1) default \'n\',
            link NVARCHAR(255) DEFAULT NULL,
            linktitel NVARCHAR(255) DEFAULT NULL,
            target NVARCHAR(255) NOT NULL,
            PRIMARY KEY (id))',
        'faqcustompages' => 'CREATE TABLE %sfaqcustompages (
            id INT NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            page_title NVARCHAR(255) NOT NULL,
            slug NVARCHAR(255) NOT NULL,
            content NVARCHAR(MAX) NOT NULL,
            author_name NVARCHAR(255) NOT NULL,
            author_email NVARCHAR(255) NOT NULL,
            active CHAR(1) NOT NULL DEFAULT \'n\',
            created DATETIME NOT NULL DEFAULT GETDATE(),
            updated DATETIME NULL,
            seo_title NVARCHAR(60) NULL,
            seo_description NVARCHAR(160) NULL,
            seo_robots NVARCHAR(50) NOT NULL DEFAULT \'index,follow\',
            PRIMARY KEY (id, lang))',
        'faqquestions' => 'CREATE TABLE %sfaqquestions (
            id INTEGER NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            username NVARCHAR(100) NOT NULL,
            email NVARCHAR(100) NOT NULL,
            category_id INTEGER NOT NULL,
            question NVARCHAR(MAX) NOT NULL,
            created NVARCHAR(20) NOT NULL,
            is_visible char(1) default \'Y\',
            answer_id INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (id))',
        'faqquestion_history' => 'CREATE TABLE %sfaqquestion_history (
            id INTEGER NOT NULL,
            question_id INTEGER NOT NULL,
            question_lang NVARCHAR(5) NOT NULL,
            event_type NVARCHAR(20) NOT NULL,
            user_id INTEGER NOT NULL DEFAULT -1,
            username NVARCHAR(100) NOT NULL,
            faq_id INTEGER NOT NULL DEFAULT 0,
            created NVARCHAR(20) NOT NULL,
            PRIMARY KEY (id))',
        'faqquestion_history_idx' => 'CREATE INDEX idx_faqquestion_history ON %sfaqquestion_history (question_id, question_lang)',
        'faqrating_feedback' => 'CREATE TABLE %sfaqrating_feedback (
            id INTEGER NOT NULL,
            faq_id INTEGER NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            reason NVARCHAR(32) NOT NULL,
            comment NVARCHAR(MAX) NULL,
            created DATETIME,
            PRIMARY KEY (id))',
        'faqrating_feedback_idx' => 'CREATE INDEX idx_faqrating_feedback_faq ON %sfaqrating_feedback (faq_id, lang)',
        'faqright' => 'CREATE TABLE %sfaqright (
            right_id INTEGER NOT NULL,
            name NVARCHAR(50) NULL,
            description NVARCHAR(MAX) NULL,
            for_users INTEGER NULL DEFAULT 1,
            for_groups INTEGER NULL DEFAULT 1,
            for_sections INTEGER NULL DEFAULT 1,
            PRIMARY KEY (right_id))',
        'faqsearches' => 'CREATE TABLE %sfaqsearches (
            id INTEGER NOT NULL ,
            lang NVARCHAR(5) NOT NULL ,
            searchterm NVARCHAR(255) NOT NULL ,
            searchdate DATETIME,
            results INTEGER NULL,
            category_id INTEGER NULL,
            PRIMARY KEY (id, lang))',
        'faqseo' => 'CREATE TABLE %sfaqseo (
            id INT NOT NULL,
            type NVARCHAR(32) NOT NULL,
            reference_id INT NOT NULL,
            reference_language NVARCHAR(5) NOT NULL,
            title NVARCHAR(MAX) NULL,
            description NVARCHAR(MAX) NULL,
            slug NVARCHAR(MAX) NULL,
            created DATE NOT NULL DEFAULT GETDATE(),
            PRIMARY KEY (id))',
        'faqsearches_searchterm_idx' => 'CREATE INDEX idx_faqsearches_searchterm ON %sfaqsearches (searchterm)',
        'faqsearches_date_term_idx' => 'CREATE INDEX idx_faqsearches_date_term ON %sfaqsearches (searchdate, searchterm)',
        'faqsearches_date_term_lang_idx' => 'CREATE INDEX idx_faqsearches_date_term_lang ON %sfaqsearches (searchdate, searchterm, lang)',
        'faqsearches_results_date_idx' => 'CREATE INDEX idx_faqsearches_results_date ON %sfaqsearches (results, searchdate)',
        'faqstopwords' => 'CREATE TABLE %sfaqstopwords (
            id INTEGER NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            stopword NVARCHAR(64) NOT NULL,
            PRIMARY KEY (id, lang))',
        'faqtags' => 'CREATE TABLE %sfaqtags (
            tagging_id INTEGER NOT NULL,
            tagging_name NVARCHAR(255) NOT NULL ,
            PRIMARY KEY (tagging_id, tagging_name))',
        'faqtemplates' => 'CREATE TABLE %sfaqtemplates (
            id INTEGER NOT NULL,
            name NVARCHAR(255) NOT NULL,
            content NVARCHAR(MAX) NOT NULL,
            PRIMARY KEY (id))',
        'faquser' => 'CREATE TABLE %sfaquser (
            user_id INTEGER NOT NULL,
            login NVARCHAR(128) NOT NULL,
            session_id NVARCHAR(150) NULL,
            session_timestamp INTEGER NULL,
            ip NVARCHAR(64) NULL,
            account_status NVARCHAR(50) NULL,
            last_login NVARCHAR(14) NULL,
            auth_source NVARCHAR(100) NULL,
            member_since NVARCHAR(14) NULL,
            remember_me NVARCHAR(150) NULL,
            success INTEGER NULL DEFAULT 1,
            is_superadmin INTEGER NULL DEFAULT 0,
            login_attempts INTEGER NULL DEFAULT 0,
            refresh_token NVARCHAR(MAX) NULL DEFAULT NULL,
            access_token NVARCHAR(MAX) NULL DEFAULT NULL,
            code_verifier NVARCHAR(255) NULL DEFAULT NULL,
            jwt NVARCHAR(MAX) NULL DEFAULT NULL,
            webauthnkeys NVARCHAR(MAX) NULL DEFAULT NULL,
            PRIMARY KEY (user_id))',
        'faquserdata' => 'CREATE TABLE %sfaquserdata (
            user_id INTEGER NOT NULL,
            last_modified NVARCHAR(14) NULL,
            display_name NVARCHAR(128) NULL,
            email NVARCHAR(128) NULL,
            keycloak_sub NVARCHAR(255) NULL,
            oidc_sub NVARCHAR(255) NULL,
            oidc_iss NVARCHAR(255) NULL,
            is_visible INTEGER NULL DEFAULT 0,
            twofactor_enabled INTEGER NULL DEFAULT 0,
            secret NVARCHAR(128) NULL DEFAULT NULL)',
        'faquserlogin' => 'CREATE TABLE %sfaquserlogin (
            login NVARCHAR(128) NOT NULL,
            pass NVARCHAR(80) NULL,
            domain NVARCHAR(255) NULL,
            PRIMARY KEY (login))',
        'faquser_group' => 'CREATE TABLE %sfaquser_group (
            user_id INTEGER NOT NULL,
            group_id INTEGER NOT NULL,
            PRIMARY KEY (user_id, group_id))',
        'faquser_right' => 'CREATE TABLE %sfaquser_right (
            user_id INTEGER NOT NULL,
            right_id INTEGER NOT NULL,
            PRIMARY KEY (user_id, right_id))',
        'faqvisits' => 'CREATE TABLE %sfaqvisits (
            id INTEGER NOT NULL,
            lang NVARCHAR(5) NOT NULL,
            visits INTEGER NOT NULL,
            last_visit INTEGER NOT NULL,
            PRIMARY KEY (id, lang))',
        'faqvisitsdaily' => 'CREATE TABLE %sfaqvisitsdaily (
            day NVARCHAR(10) NOT NULL,
            visits INTEGER NOT NULL,
            PRIMARY KEY (day))',
        'faqvoting' => 'CREATE TABLE %sfaqvoting (
            id INTEGER NOT NULL,
            artikel SMALLINT NOT NULL,
            vote SMALLINT NOT NULL,
            usr SMALLINT NOT NULL,
            datum NVARCHAR(20) DEFAULT \'\',
            ip NVARCHAR(15) DEFAULT \'\',
            PRIMARY KEY (id))',
        'faqchat_messages' => 'CREATE TABLE %sfaqchat_messages (
            id INTEGER IDENTITY(1,1) NOT NULL,
            sender_id INTEGER NOT NULL,
            recipient_id INTEGER NOT NULL,
            message NVARCHAR(MAX) NOT NULL,
            is_read INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT GETDATE(),
            PRIMARY KEY (id))',
        'faqchat_messages_idx_sender' => 'CREATE INDEX idx_chat_sender ON %sfaqchat_messages (sender_id)',
        'faqchat_messages_idx_recipient' => 'CREATE INDEX idx_chat_recipient ON %sfaqchat_messages (recipient_id)',
        'faqchat_messages_idx_conversation' => 'CREATE INDEX idx_chat_conversation ON %sfaqchat_messages (sender_id, recipient_id)',
        'faqchat_messages_idx_created' => 'CREATE INDEX idx_chat_created ON %sfaqchat_messages (created_at)',
    ];

    /**
     * Constructor.
     */
    public function __construct(Configuration $configuration)
    {
        $this->configuration = $configuration;
    }

    /**
     * Executes all CREATE TABLE and CREATE INDEX statements.
     */
    public function createTables(string $prefix = '', ?string $schema = null): bool
    {
        if ($schema !== null && $schema !== '') {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $schema)) {
                return false;
            }

            $schemaLiteral = str_replace("'", replace: "''", subject: $schema);
            $schemaIdentifier = sprintf('[%s]', str_replace(']', replace: ']]', subject: $schema));

            if (!$this->configuration->getDb()->query(sprintf(
                "IF NOT EXISTS (SELECT * FROM sys.schemas WHERE name = '%s') EXEC('CREATE SCHEMA %s')",
                $schemaLiteral,
                $schemaIdentifier,
            ))) {
                return false;
            }
        }

        foreach ($this->createTableStatements as $createTableStatement) {
            $result = $this->configuration->getDb()->query(sprintf($createTableStatement, $prefix));

            if (!$result) {
                return false;
            }
        }

        return true;
    }
}
