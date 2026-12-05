-- SURSEA Maritime Hub Database Schema & Default Administrator Account
-- Compatible with MySQL / MariaDB (WAMP phpMyAdmin)

CREATE DATABASE IF NOT EXISTS `sursea` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `sursea`;

CREATE TABLE IF NOT EXISTS `users` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(255) NOT NULL UNIQUE,
    `name` VARCHAR(255) NOT NULL,
    `email` VARCHAR(255) NOT NULL UNIQUE,
    `email_verified_at` TIMESTAMP NULL DEFAULT NULL,
    `password` VARCHAR(255) NOT NULL,
    `role` VARCHAR(20) NOT NULL DEFAULT 'passenger',
    `contact` VARCHAR(30) NULL DEFAULT NULL,
    `address` VARCHAR(255) NULL DEFAULT NULL,
    `emergency_contact` VARCHAR(255) NULL DEFAULT NULL,
    `title` VARCHAR(255) NULL DEFAULT NULL,
    `department` VARCHAR(255) NULL DEFAULT NULL,
    `office` VARCHAR(255) NULL DEFAULT NULL,
    `business` VARCHAR(255) NULL DEFAULT NULL,
    `lantsa` VARCHAR(255) NULL DEFAULT NULL,
    `service` VARCHAR(255) NOT NULL DEFAULT 'Passenger & Cargo',
    `seats` INT NOT NULL DEFAULT 40,
    `route` VARCHAR(255) NOT NULL DEFAULT 'Pending route assignment',
    `app_id` VARCHAR(30) NULL DEFAULT NULL UNIQUE,
    `approved` TINYINT(1) NOT NULL DEFAULT 0,
    `application_status` VARCHAR(30) NOT NULL DEFAULT 'Pending',
    `decision_note` TEXT NULL DEFAULT NULL,
    `preferences` JSON NULL DEFAULT NULL,
    `remember_token` VARCHAR(100) NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `users_role_index` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `operator_documents` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `app_id` VARCHAR(30) NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `filename` VARCHAR(255) NOT NULL,
    `path` VARCHAR(255) NOT NULL,
    `size` VARCHAR(40) NOT NULL DEFAULT '0 KB',
    `type` VARCHAR(20) NOT NULL DEFAULT 'PDF',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `operator_documents_app_id_index` (`app_id`),
    CONSTRAINT `operator_documents_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `route_requests` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(30) NOT NULL UNIQUE,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `business` VARCHAR(255) NOT NULL,
    `operator` VARCHAR(255) NOT NULL,
    `lantsa` VARCHAR(255) NOT NULL,
    `route` VARCHAR(255) NOT NULL,
    `port` VARCHAR(255) NOT NULL DEFAULT 'Surigao City Port',
    `fare` VARCHAR(40) NOT NULL DEFAULT '150',
    `cargo_fee` VARCHAR(50) NOT NULL DEFAULT '25 / item',
    `type` VARCHAR(40) NOT NULL DEFAULT 'Passenger & Cargo',
    `seats` INT NOT NULL DEFAULT 40,
    `notes` TEXT NULL DEFAULT NULL,
    `status` VARCHAR(30) NOT NULL DEFAULT 'Pending',
    `operator_status` VARCHAR(30) NOT NULL DEFAULT 'Active',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `route_requests_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lantsas` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(30) NOT NULL UNIQUE,
    `lantsa` VARCHAR(255) NOT NULL,
    `operator` VARCHAR(255) NOT NULL,
    `type` VARCHAR(40) NOT NULL DEFAULT 'Passenger & Cargo',
    `route` VARCHAR(255) NOT NULL,
    `port` VARCHAR(255) NOT NULL DEFAULT 'Surigao City Port',
    `seats` INT NOT NULL DEFAULT 40,
    `cargo_limit` VARCHAR(40) NOT NULL DEFAULT '60 items',
    `fare` INT NOT NULL DEFAULT 150,
    `status` VARCHAR(30) NOT NULL DEFAULT 'Active',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `lantsas_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `trips` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(30) NOT NULL UNIQUE,
    `departure` VARCHAR(40) NOT NULL,
    `arrival` VARCHAR(40) NOT NULL DEFAULT '12:00 PM',
    `date` VARCHAR(50) NOT NULL,
    `route` VARCHAR(255) NOT NULL,
    `port` VARCHAR(255) NOT NULL DEFAULT 'Surigao City Port',
    `lantsa` VARCHAR(255) NOT NULL,
    `operator` VARCHAR(255) NOT NULL,
    `capacity` INT NOT NULL DEFAULT 40,
    `reserved` INT NOT NULL DEFAULT 0,
    `seats_left` VARCHAR(40) NOT NULL DEFAULT '40 left',
    `cargo_count` INT NOT NULL DEFAULT 0,
    `status` VARCHAR(30) NOT NULL DEFAULT 'Scheduled',
    `op_status` VARCHAR(30) NOT NULL DEFAULT 'Available',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `trips_lantsa_index` (`lantsa`),
    INDEX `trips_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `manifests` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `ref` VARCHAR(40) NOT NULL UNIQUE,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `username` VARCHAR(80) NULL DEFAULT NULL,
    `trip_code` VARCHAR(30) NULL DEFAULT NULL,
    `name` VARCHAR(255) NOT NULL,
    `contact` VARCHAR(30) NOT NULL,
    `route` VARCHAR(255) NOT NULL,
    `departure` VARCHAR(40) NOT NULL DEFAULT '12:00 PM',
    `date` VARCHAR(50) NOT NULL,
    `lantsa` VARCHAR(255) NOT NULL,
    `passengers` INT NOT NULL DEFAULT 1,
    `cargo_qty` INT NOT NULL DEFAULT 0,
    `cargo_desc` VARCHAR(255) NOT NULL DEFAULT 'None',
    `total` INT NOT NULL DEFAULT 150,
    `is_waitlist` TINYINT(1) NOT NULL DEFAULT 0,
    `active_for_user` TINYINT(1) NOT NULL DEFAULT 1,
    `status` VARCHAR(30) NOT NULL DEFAULT 'Reserved',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `manifests_username_index` (`username`),
    INDEX `manifests_lantsa_index` (`lantsa`),
    INDEX `manifests_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cargos` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `ref` VARCHAR(40) NOT NULL UNIQUE,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `trip_code` VARCHAR(30) NULL DEFAULT NULL,
    `sender` VARCHAR(255) NOT NULL,
    `sender_contact` VARCHAR(30) NOT NULL,
    `receiver` VARCHAR(255) NOT NULL,
    `receiver_contact` VARCHAR(30) NOT NULL,
    `items` VARCHAR(255) NOT NULL,
    `qty` INT NOT NULL DEFAULT 1,
    `route` VARCHAR(255) NOT NULL,
    `departure` VARCHAR(40) NOT NULL DEFAULT '12:00 PM',
    `lantsa` VARCHAR(255) NOT NULL,
    `fee` INT NOT NULL DEFAULT 25,
    `status` VARCHAR(30) NOT NULL DEFAULT 'Pending',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `cargos_lantsa_index` (`lantsa`),
    INDEX `cargos_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `passenger_transactions` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tx_code` VARCHAR(30) NOT NULL UNIQUE,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `username` VARCHAR(80) NULL DEFAULT NULL,
    `ref` VARCHAR(40) NOT NULL,
    `category` VARCHAR(50) NOT NULL,
    `type` VARCHAR(30) NOT NULL DEFAULT 'passenger',
    `name` VARCHAR(255) NULL DEFAULT NULL,
    `contact` VARCHAR(30) NULL DEFAULT NULL,
    `sender` VARCHAR(255) NULL DEFAULT NULL,
    `sender_contact` VARCHAR(30) NULL DEFAULT NULL,
    `receiver` VARCHAR(255) NULL DEFAULT NULL,
    `receiver_contact` VARCHAR(30) NULL DEFAULT NULL,
    `route` VARCHAR(255) NOT NULL,
    `date` VARCHAR(80) NOT NULL,
    `lantsa` VARCHAR(255) NOT NULL,
    `passengers` INT NOT NULL DEFAULT 0,
    `cargo_qty` INT NOT NULL DEFAULT 0,
    `qty` INT NOT NULL DEFAULT 0,
    `items` VARCHAR(255) NOT NULL DEFAULT 'None',
    `total` INT NOT NULL DEFAULT 0,
    `status` VARCHAR(30) NOT NULL DEFAULT 'Reserved',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `passenger_transactions_username_index` (`username`),
    INDEX `passenger_transactions_ref_index` (`ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `key` VARCHAR(80) NOT NULL UNIQUE,
    `value` TEXT NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
    `email` VARCHAR(255) NOT NULL PRIMARY KEY,
    `token` VARCHAR(255) NOT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sessions` (
    `id` VARCHAR(255) NOT NULL PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `ip_address` VARCHAR(45) NULL DEFAULT NULL,
    `user_agent` TEXT NULL DEFAULT NULL,
    `payload` LONGTEXT NOT NULL,
    `last_activity` INT NOT NULL,
    INDEX `sessions_user_id_index` (`user_id`),
    INDEX `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cache` (
    `key` VARCHAR(255) NOT NULL PRIMARY KEY,
    `value` MEDIUMTEXT NOT NULL,
    `expiration` BIGINT NOT NULL,
    INDEX `cache_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cache_locks` (
    `key` VARCHAR(255) NOT NULL PRIMARY KEY,
    `owner` VARCHAR(255) NOT NULL,
    `expiration` BIGINT NOT NULL,
    INDEX `cache_locks_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `jobs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `queue` VARCHAR(255) NOT NULL,
    `payload` LONGTEXT NOT NULL,
    `attempts` TINYINT UNSIGNED NOT NULL,
    `reserved_at` INT UNSIGNED NULL DEFAULT NULL,
    `available_at` INT UNSIGNED NOT NULL,
    `created_at` INT UNSIGNED NOT NULL,
    INDEX `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `job_batches` (
    `id` VARCHAR(255) NOT NULL PRIMARY KEY,
    `name` VARCHAR(255) NOT NULL,
    `total_jobs` INT NOT NULL,
    `pending_jobs` INT NOT NULL,
    `failed_jobs` INT NOT NULL,
    `failed_job_ids` LONGTEXT NOT NULL,
    `options` MEDIUMTEXT NULL DEFAULT NULL,
    `cancelled_at` INT NULL DEFAULT NULL,
    `created_at` INT NOT NULL,
    `finished_at` INT NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `failed_jobs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `uuid` VARCHAR(255) NOT NULL UNIQUE,
    `connection` TEXT NOT NULL,
    `queue` TEXT NOT NULL,
    `payload` LONGTEXT NOT NULL,
    `exception` LONGTEXT NOT NULL,
    `failed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `personal_access_tokens` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `tokenable_type` VARCHAR(255) NOT NULL,
    `tokenable_id` BIGINT UNSIGNED NOT NULL,
    `name` TEXT NOT NULL,
    `token` VARCHAR(64) NOT NULL UNIQUE,
    `abilities` TEXT NULL DEFAULT NULL,
    `last_used_at` TIMESTAMP NULL DEFAULT NULL,
    `expires_at` TIMESTAMP NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`, `tokenable_id`),
    INDEX `personal_access_tokens_expires_at_index` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Default Administrator Account ONLY (Username: admin / Email: admin@sursea.example / Password: password)
INSERT INTO `users` (`username`, `name`, `email`, `password`, `role`, `contact`, `title`, `department`, `office`, `approved`, `application_status`)
VALUES (
    'admin',
    'Administrator',
    'admin@sursea.example',
    '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'admin',
    '+63 917 555 0100',
    'Port Operations & Maritime System Administrator',
    'SURSEA Maritime Development Office',
    'Surigao City Port Authority Terminal, Surigao del Norte',
    1,
    'Approved'
) ON DUPLICATE KEY UPDATE `role` = 'admin', `approved` = 1, `application_status` = 'Approved';
