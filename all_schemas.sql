-- EduSys Consolidated 15-Table Schema
-- Replaces 58 legacy/dynamic tables with 15 unified InnoDB tables while preserving 100% of features.

SET FOREIGN_KEY_CHECKS = 0;

-- 1. users (merges users, students, teachers, teacher_locations, ai_predictions)
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(150) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `role` ENUM('admin','teacher','student','parent') NOT NULL DEFAULT 'student',
  `avatar` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('active','inactive','pending') DEFAULT 'active',
  -- Student attributes
  `roll_number` VARCHAR(50) DEFAULT NULL,
  `date_of_birth` DATE DEFAULT NULL,
  `gender` ENUM('male','female','other') DEFAULT NULL,
  `phone` VARCHAR(20) DEFAULT NULL,
  `address` TEXT DEFAULT NULL,
  `parent_name` VARCHAR(150) DEFAULT NULL,
  `parent_phone` VARCHAR(20) DEFAULT NULL,
  `grade` VARCHAR(20) DEFAULT NULL,
  `admission_date` DATE DEFAULT NULL,
  `prediction_json` LONGTEXT DEFAULT NULL,
  -- Teacher, KYC & Offline Location attributes
  `qualification` VARCHAR(255) DEFAULT NULL,
  `specialization` VARCHAR(255) DEFAULT NULL,
  `experience_years` INT(11) DEFAULT 0,
  `salary` DECIMAL(10,2) DEFAULT 0.00,
  `document_path` VARCHAR(255) DEFAULT NULL,
  `approval_status` ENUM('pending','approved','rejected') DEFAULT 'approved',
  `joined_date` DATE DEFAULT NULL,
  `rating` DECIMAL(3,2) DEFAULT 0.00,
  `verification_status` ENUM('pending_submission','submitted','verified','rejected') DEFAULT 'pending_submission',
  `aadhar_number` VARCHAR(20) DEFAULT NULL,
  `aadhar_file` VARCHAR(255) DEFAULT NULL,
  `certificate_file` VARCHAR(255) DEFAULT NULL,
  `ocr_analysis` LONGTEXT DEFAULT NULL,
  `aadhar_status` ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  `certificate_status` ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `city` VARCHAR(100) DEFAULT NULL,
  `pincode` VARCHAR(20) DEFAULT NULL,
  `is_offline_active` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `roll_number` (`roll_number`),
  KEY `idx_users_role_status` (`role`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. parent_students
CREATE TABLE IF NOT EXISTS `parent_students` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `parent_id` INT(11) NOT NULL,
  `student_id` INT(11) NOT NULL,
  `relationship` VARCHAR(50) DEFAULT 'guardian',
  `is_primary` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_parent_student` (`parent_id`, `student_id`),
  KEY `idx_parent` (`parent_id`),
  KEY `idx_student` (`student_id`),
  CONSTRAINT `fk_ps_parent` FOREIGN KEY (`parent_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ps_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. app_settings (merges ai_settings, fee_settings, subjects)
CREATE TABLE IF NOT EXISTS `app_settings` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `setting_group` ENUM('subject','ai','fee') NOT NULL,
  `setting_key` VARCHAR(80) NOT NULL,
  `setting_value` TEXT DEFAULT NULL,
  `meta_json` TEXT DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_grp_key` (`setting_group`, `setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. batches (merges batches, offline_batches, packages)
CREATE TABLE IF NOT EXISTS `batches` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `batch_type` ENUM('online_batch','offline_batch','package') NOT NULL DEFAULT 'online_batch',
  `name` VARCHAR(200) NOT NULL,
  `description` TEXT DEFAULT NULL,
  `teacher_id` INT(11) DEFAULT NULL,
  `subject_id` INT(11) DEFAULT NULL,
  `grade` VARCHAR(50) DEFAULT NULL,
  `schedule` TEXT DEFAULT NULL,
  `max_students` INT(11) DEFAULT 30,
  `available_seats` INT(11) DEFAULT 30,
  `price` DECIMAL(10,2) DEFAULT 0.00,
  `duration_months` INT(11) DEFAULT NULL,
  `package_type` ENUM('all_subjects','specific_subject','extracurricular') DEFAULT NULL,
  `subject_ids` TEXT DEFAULT NULL,
  `status` ENUM('active','inactive') DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_batch_type` (`batch_type`, `status`),
  KEY `idx_batch_teacher` (`teacher_id`),
  KEY `idx_batch_subject` (`subject_id`),
  CONSTRAINT `fk_batches_teacher` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. batch_enrollments (merges batch_students, admission_requests, offline_batch_requests)
CREATE TABLE IF NOT EXISTS `batch_enrollments` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `batch_id` INT(11) NOT NULL,
  `student_id` INT(11) NOT NULL,
  `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `remarks` TEXT DEFAULT NULL,
  `requested_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `enrolled_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_be_batch` (`batch_id`, `status`),
  KEY `idx_be_student` (`student_id`, `status`),
  CONSTRAINT `fk_be_batch` FOREIGN KEY (`batch_id`) REFERENCES `batches` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_be_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. sessions (merges live_classes, schedules, session_bookings, ptm_requests, recordings)
CREATE TABLE IF NOT EXISTS `sessions` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `session_type` ENUM('live_class','weekly_schedule','one_on_one','ptm') NOT NULL DEFAULT 'live_class',
  `title` VARCHAR(255) DEFAULT NULL,
  `batch_id` INT(11) DEFAULT NULL,
  `teacher_id` INT(11) DEFAULT NULL,
  `student_id` INT(11) DEFAULT NULL,
  `parent_id` INT(11) DEFAULT NULL,
  `room_id` VARCHAR(100) DEFAULT NULL,
  `day_of_week` ENUM('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday') DEFAULT NULL,
  `scheduled_at` DATETIME DEFAULT NULL,
  `start_time` DATETIME DEFAULT NULL,
  `end_time` DATETIME DEFAULT NULL,
  `slot_start` TIME DEFAULT NULL,
  `slot_end` TIME DEFAULT NULL,
  `duration_minutes` INT(11) DEFAULT 60,
  `location` VARCHAR(200) DEFAULT 'Online',
  `status` ENUM('scheduled','live','ended','pending','approved','rejected','completed') DEFAULT 'scheduled',
  `meeting_status` ENUM('not_started','live','ended') NOT NULL DEFAULT 'not_started',
  `reason` TEXT DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `recording_url` VARCHAR(255) DEFAULT NULL,
  `recordings_json` LONGTEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_room_id` (`room_id`),
  KEY `idx_sess_type` (`session_type`, `status`),
  KEY `idx_sess_teacher` (`teacher_id`),
  KEY `idx_sess_batch` (`batch_id`),
  KEY `idx_sess_student` (`student_id`),
  KEY `idx_sess_parent` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. webrtc_signals (merges webrtc_peers, webrtc_signals, session_peers, session_signals)
CREATE TABLE IF NOT EXISTS `webrtc_signals` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `session_id` INT(11) NOT NULL,
  `from_user` INT(11) NOT NULL,
  `to_user` INT(11) NOT NULL DEFAULT 0,
  `signal_type` VARCHAR(20) NOT NULL,
  `peer_key` VARCHAR(64) DEFAULT NULL,
  `signal_data` LONGTEXT NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `last_ping` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_peer_key` (`peer_key`),
  KEY `idx_sig_poll` (`session_id`, `to_user`, `is_read`),
  KEY `idx_sig_ping` (`session_id`, `signal_type`, `last_ping`),
  CONSTRAINT `fk_ws_session` FOREIGN KEY (`session_id`) REFERENCES `sessions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. attendance (merges attendance, teacher_attendance, live_attendance, exam_attendance)
CREATE TABLE IF NOT EXISTS `attendance` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `context_type` ENUM('batch_daily','teacher_daily','live_class','exam') NOT NULL DEFAULT 'batch_daily',
  `context_id` INT(11) NOT NULL DEFAULT 0,
  `user_id` INT(11) NOT NULL,
  `att_date` DATE NOT NULL DEFAULT '1970-01-01',
  `status` ENUM('present','absent','late') DEFAULT 'present',
  `marked_by` INT(11) DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `join_time` DATETIME DEFAULT NULL,
  `leave_time` DATETIME DEFAULT NULL,
  `duration` INT(11) DEFAULT 0,
  `percentage` DECIMAL(5,2) DEFAULT 0.00,
  `attention_score` DECIMAL(5,2) DEFAULT NULL,
  `attention_state` VARCHAR(50) DEFAULT NULL,
  `drowsy_alerts` INT(11) NOT NULL DEFAULT 0,
  `absent_alerts` INT(11) NOT NULL DEFAULT 0,
  `attention_updated_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_att` (`context_type`, `context_id`, `user_id`, `att_date`),
  KEY `idx_att_user` (`user_id`, `context_type`),
  CONSTRAINT `fk_att_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. learning_resources (merges study_materials, assignments)
CREATE TABLE IF NOT EXISTS `learning_resources` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `resource_kind` ENUM('material','assignment') NOT NULL DEFAULT 'material',
  `title` VARCHAR(200) NOT NULL,
  `description` TEXT DEFAULT NULL,
  `subject_id` INT(11) DEFAULT NULL,
  `batch_id` INT(11) DEFAULT NULL,
  `uploaded_by` INT(11) DEFAULT NULL,
  `file_path` VARCHAR(255) DEFAULT NULL,
  `type` ENUM('pdf','video','image','link','assignment') DEFAULT 'pdf',
  `due_date` DATETIME DEFAULT NULL,
  `download_count` INT(11) DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lr_kind` (`resource_kind`, `batch_id`, `subject_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. submissions
CREATE TABLE IF NOT EXISTS `submissions` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `assignment_id` INT(11) NOT NULL,
  `student_id` INT(11) NOT NULL,
  `file_path` VARCHAR(255) DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `marks` DECIMAL(5,2) DEFAULT NULL,
  `feedback` TEXT DEFAULT NULL,
  `submitted_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status` ENUM('submitted','graded','late') DEFAULT 'submitted',
  PRIMARY KEY (`id`),
  KEY `idx_sub_assign` (`assignment_id`),
  KEY `idx_sub_student` (`student_id`),
  CONSTRAINT `fk_sub_assign` FOREIGN KEY (`assignment_id`) REFERENCES `learning_resources` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sub_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. assessments (merges exams, test_questions, aptitude_questions)
CREATE TABLE IF NOT EXISTS `assessments` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `assessment_type` ENUM('unit_test','mid_term','final','practice','aptitude') NOT NULL DEFAULT 'unit_test',
  `title` VARCHAR(255) NOT NULL,
  `subject_id` INT(11) DEFAULT NULL,
  `batch_id` INT(11) DEFAULT NULL,
  `exam_date` DATE DEFAULT NULL,
  `total_marks` INT(11) DEFAULT 100,
  `pass_marks` INT(11) DEFAULT 40,
  `is_published` TINYINT(1) NOT NULL DEFAULT 0,
  `questions_json` LONGTEXT DEFAULT NULL,
  `created_by` INT(11) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_assess_type` (`assessment_type`, `batch_id`, `subject_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. assessment_results (merges test_attempts, results, aptitude_results)
CREATE TABLE IF NOT EXISTS `assessment_results` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `assessment_id` INT(11) NOT NULL,
  `student_id` INT(11) NOT NULL,
  `answers_json` LONGTEXT DEFAULT NULL,
  `question_marks_json` LONGTEXT DEFAULT NULL,
  `marks_obtained` DECIMAL(6,2) DEFAULT 0.00,
  `total_marks` INT(11) DEFAULT 0,
  `grade_letter` VARCHAR(5) DEFAULT NULL,
  `is_evaluated` TINYINT(1) NOT NULL DEFAULT 0,
  `is_published` TINYINT(1) NOT NULL DEFAULT 1,
  `remarks` TEXT DEFAULT NULL,
  `evaluated_at` DATETIME DEFAULT NULL,
  `category_scores_json` LONGTEXT DEFAULT NULL,
  `interest_area` VARCHAR(50) DEFAULT NULL,
  `learning_path` TEXT DEFAULT NULL,
  `interest_prediction` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ar_assess_stu` (`assessment_id`, `student_id`),
  KEY `idx_ar_stu` (`student_id`),
  CONSTRAINT `fk_ar_assess` FOREIGN KEY (`assessment_id`) REFERENCES `assessments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ar_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. communications (merges messages, live_messages, doubts, live_doubts, live_doubt_replies, forum_posts, forum_replies, notices, notifications, ai_chat_logs)
CREATE TABLE IF NOT EXISTS `communications` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `channel_type` ENUM('dm','batch_chat','session_chat','doubt','live_doubt','forum','notice','notification','ai_log') NOT NULL,
  `sub_type` VARCHAR(50) DEFAULT NULL,
  `parent_id` INT(11) DEFAULT NULL,
  `sender_id` INT(11) DEFAULT NULL,
  `target_id` INT(11) DEFAULT NULL,
  `subject_id` INT(11) DEFAULT NULL,
  `title` VARCHAR(255) DEFAULT NULL,
  `body` TEXT DEFAULT NULL,
  `reply_text` TEXT DEFAULT NULL,
  `answered_by` INT(11) DEFAULT NULL,
  `category` VARCHAR(100) DEFAULT NULL,
  `status` VARCHAR(30) DEFAULT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
  `likes` INT(11) NOT NULL DEFAULT 0,
  `replies_count` INT(11) NOT NULL DEFAULT 0,
  `meta_json` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_comm_chan` (`channel_type`, `target_id`, `is_read`, `id`),
  KEY `idx_comm_parent` (`parent_id`),
  KEY `idx_comm_sender` (`sender_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. support_tickets (merges complaints, helpdesk_tickets, feedback)
CREATE TABLE IF NOT EXISTS `support_tickets` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `entry_type` ENUM('complaint','ticket','feedback') NOT NULL,
  `user_id` INT(11) NOT NULL,
  `target_user_id` INT(11) DEFAULT NULL,
  `target_type` ENUM('teacher','course','platform') DEFAULT 'platform',
  `subject` VARCHAR(200) DEFAULT NULL,
  `body` TEXT DEFAULT NULL,
  `priority` ENUM('low','medium','high') DEFAULT 'medium',
  `rating` INT(11) DEFAULT 5,
  `status` ENUM('open','in_review','in_progress','resolved','closed') DEFAULT 'open',
  `admin_response` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_st_type` (`entry_type`, `status`),
  KEY `idx_st_user` (`user_id`),
  CONSTRAINT `fk_st_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. finance_ledger (merges fees, fee_collections, salary, salary_requests, payout_requests)
CREATE TABLE IF NOT EXISTS `finance_ledger` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `entry_type` ENUM('fee_campaign','fee','salary','salary_request','payout_request') NOT NULL,
  `parent_id` INT(11) DEFAULT NULL,
  `user_id` INT(11) DEFAULT NULL,
  `counterparty_id` INT(11) DEFAULT NULL,
  `batch_id` INT(11) DEFAULT NULL,
  `title_desc` TEXT DEFAULT NULL,
  `amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `admin_share` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `teacher_share` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `split_processed` TINYINT(1) NOT NULL DEFAULT 0,
  `billing_month` VARCHAR(7) DEFAULT NULL,
  `period_month` VARCHAR(20) DEFAULT NULL,
  `period_year` INT(11) DEFAULT NULL,
  `scope` ENUM('all_students','by_batch','single_batch') DEFAULT NULL,
  `due_date` DATE DEFAULT NULL,
  `paid_date` DATE DEFAULT NULL,
  `paid_at` DATETIME DEFAULT NULL,
  `payment_method` VARCHAR(50) DEFAULT NULL,
  `transaction_id` VARCHAR(100) DEFAULT NULL,
  `status` VARCHAR(30) DEFAULT 'unpaid',
  `details_text` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fin_main` (`entry_type`, `user_id`, `status`),
  KEY `idx_fin_parent` (`parent_id`),
  KEY `idx_fin_cp` (`counterparty_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
