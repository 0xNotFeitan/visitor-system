-- Visitor Management System - Installation Database Script
-- Creates the database tables and inserts sample destinations and unassigned keycards.
-- It must NOT be treated as production data.
-- Database: visitor_db
--
-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Updated: Nov 23, 2026
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `visitor_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `destinations`
--

CREATE TABLE `destinations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `range_start` int(11) NOT NULL,
  `range_end` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `destinations`
--

INSERT INTO `destinations` (`id`, `name`, `range_start`, `range_end`) VALUES
(1, 'Director''s Office', 1000, 1020),
(2, 'ITeMS Board Secretariat', 2000, 2020),
(3, 'Gaming Hub', 3000, 3020),
(4, 'NelFund Support', 4000, 4020),
(5, 'Directorate''s', 5000, 5020);


-- --------------------------------------------------------

--
-- Table structure for table `keycards`
--

CREATE TABLE `keycards` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `card_number` int(11) NOT NULL,
  `destination_id` int(11) NOT NULL,
  `is_assigned` tinyint(1) DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `card_number` (`card_number`),
  KEY `destination_id` (`destination_id`)
) ENGINE=InnoDB AUTO_INCREMENT=106 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `keycards`
--

INSERT INTO `keycards` (`id`, `card_number`, `destination_id`, `is_assigned`) VALUES
(1, 1000, 1, 0),
(2, 1001, 1, 0),
(3, 1002, 1, 0),
(4, 1003, 1, 0),
(5, 1004, 1, 0),
(6, 1005, 1, 0),
(7, 1006, 1, 0),
(8, 1007, 1, 0),
(9, 1008, 1, 0),
(10, 1009, 1, 0),
(11, 1010, 1, 0),
(12, 1011, 1, 0),
(13, 1012, 1, 0),
(14, 1013, 1, 0),
(15, 1014, 1, 0),
(16, 1015, 1, 0),
(17, 1016, 1, 0),
(18, 1017, 1, 0),
(19, 1018, 1, 0),
(20, 1019, 1, 0),
(21, 1020, 1, 0),
(22, 2000, 2, 0),
(23, 2001, 2, 0),
(24, 2002, 2, 0),
(25, 2003, 2, 0),
(26, 2004, 2, 0),
(27, 2005, 2, 0),
(28, 2006, 2, 0),
(29, 2007, 2, 0),
(30, 2008, 2, 0),
(31, 2009, 2, 0),
(32, 2010, 2, 0),
(33, 2011, 2, 0),
(34, 2012, 2, 0),
(35, 2013, 2, 0),
(36, 2014, 2, 0),
(37, 2015, 2, 0),
(38, 2016, 2, 0),
(39, 2017, 2, 0),
(40, 2018, 2, 0),
(41, 2019, 2, 0),
(42, 2020, 2, 0),
(43, 3000, 3, 0),
(44, 3001, 3, 0),
(45, 3002, 3, 0),
(46, 3003, 3, 0),
(47, 3004, 3, 0),
(48, 3005, 3, 0),
(49, 3006, 3, 0),
(50, 3007, 3, 0),
(51, 3008, 3, 0),
(52, 3009, 3, 0),
(53, 3010, 3, 0),
(54, 3011, 3, 0),
(55, 3012, 3, 0),
(56, 3013, 3, 0),
(57, 3014, 3, 0),
(58, 3015, 3, 0),
(59, 3016, 3, 0),
(60, 3017, 3, 0),
(61, 3018, 3, 0),
(62, 3019, 3, 0),
(63, 3020, 3, 0),
(64, 4000, 4, 0),
(65, 4001, 4, 0),
(66, 4002, 4, 0),
(67, 4003, 4, 0),
(68, 4004, 4, 0),
(69, 4005, 4, 0),
(70, 4006, 4, 0),
(71, 4007, 4, 0),
(72, 4008, 4, 0),
(73, 4009, 4, 0),
(74, 4010, 4, 0),
(75, 4011, 4, 0),
(76, 4012, 4, 0),
(77, 4013, 4, 0),
(78, 4014, 4, 0),
(79, 4015, 4, 0),
(80, 4016, 4, 0),
(81, 4017, 4, 0),
(82, 4018, 4, 0),
(83, 4019, 4, 0),
(84, 4020, 4, 0),
(85, 5000, 5, 0),
(86, 5001, 5, 0),
(87, 5002, 5, 0),
(88, 5003, 5, 0),
(89, 5004, 5, 0),
(90, 5005, 5, 0),
(91, 5006, 5, 0),
(92, 5007, 5, 0),
(93, 5008, 5, 0),
(94, 5009, 5, 0),
(95, 5010, 5, 0),
(96, 5011, 5, 0),
(97, 5012, 5, 0),
(98, 5013, 5, 0),
(99, 5014, 5, 0),
(100, 5015, 5, 0),
(101, 5016, 5, 0),
(102, 5017, 5, 0),
(103, 5018, 5, 0),
(104, 5019, 5, 0),
(105, 5020, 5, 0);

-- --------------------------------------------------------
--
-- Table structure for table `login_attempts`
--

CREATE TABLE `login_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `username_hash` char(64) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `attempted_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_login_attempts_lookup` (`username_hash`, `ip_address`, `attempted_at`),
  KEY `idx_login_attempts_time` (`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
--
-- Table structure for table `admin_availability_log`
--

CREATE TABLE `admin_availability_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `old_status` varchar(20) NOT NULL,
  `new_status` varchar(20) NOT NULL,
  `status_message` varchar(255) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_availability_log_user` (`user_id`),
  KEY `idx_availability_log_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `visitor_id` int(11) DEFAULT NULL,
  `destination_id` int(11) DEFAULT NULL,
  `type` varchar(50) NOT NULL DEFAULT 'visitor_arrival',
  `title` varchar(150) DEFAULT NULL,
  `priority` varchar(20) NOT NULL DEFAULT 'normal',
  `message` text NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user` (`user_id`),
  KEY `idx_notifications_visitor` (`visitor_id`),
  KEY `idx_notifications_destination` (`destination_id`),
  KEY `idx_notifications_created` (`created_at`),
  KEY `idx_notifications_read` (`is_read`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('super_admin','director','receptionist','destination_admin') NOT NULL,
  `destination_id` int(11) DEFAULT NULL,
  `availability_status` enum('available','busy','unavailable','away') DEFAULT 'available',
  `status_message` varchar(255) DEFAULT NULL,
  `last_status_change` timestamp NULL DEFAULT NULL,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `active_session_token` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  KEY `fk_admin_destination` (`destination_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
--
-- Audit and administrator session history
--

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id INT(11) DEFAULT NULL,
    actor_username VARCHAR(50) NOT NULL DEFAULT 'system',
    actor_role VARCHAR(30) NOT NULL DEFAULT 'system',
    action VARCHAR(80) NOT NULL,
    entity_type VARCHAR(60) DEFAULT NULL,
    entity_id BIGINT DEFAULT NULL,
    description VARCHAR(500) NOT NULL,
    old_values LONGTEXT DEFAULT NULL,
    new_values LONGTEXT DEFAULT NULL,
    outcome ENUM('success','failure') NOT NULL DEFAULT 'success',
    ip_address VARCHAR(45) DEFAULT NULL,
    user_agent VARCHAR(255) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_audit_created (created_at),
    KEY idx_audit_actor (actor_user_id, created_at),
    KEY idx_audit_action (action, created_at),
    KEY idx_audit_entity (entity_type, entity_id),
    CONSTRAINT fk_audit_actor
        FOREIGN KEY (actor_user_id) REFERENCES users(id)
        ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS admin_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT(11) DEFAULT NULL,
    username VARCHAR(50) NOT NULL,
    role VARCHAR(30) NOT NULL,
    login_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    logout_at DATETIME DEFAULT NULL,
    end_reason ENUM('active','logout','replaced','expired') NOT NULL DEFAULT 'active',
    ip_address VARCHAR(45) DEFAULT NULL,
    user_agent VARCHAR(255) DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_admin_sessions_user (user_id, login_at),
    KEY idx_admin_sessions_active (end_reason, last_seen_at),
    KEY idx_admin_sessions_login (login_at),
    CONSTRAINT fk_admin_sessions_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
--
-- Table structure for table `installation_status`
--

CREATE TABLE `installation_status` (
  `id` tinyint(1) unsigned NOT NULL,
  `setup_completed` tinyint(1) NOT NULL DEFAULT 0,
  `completed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `installation_status` (`id`, `setup_completed`, `completed_at`)
VALUES (1, 0, NULL);

-- --------------------------------------------------------
-- Table structure for table `visitors`
--

CREATE TABLE `visitors` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `token` varchar(64) DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `fullname` varchar(100) NOT NULL,
  `visitor_type` varchar(50) NOT NULL,
  `keycard` varchar(50) DEFAULT NULL,
  `faculty_organization` varchar(150) NOT NULL,
  `phone_number` varchar(20) DEFAULT NULL,
  `purpose` varchar(255) NOT NULL,
  `visitor_message` text DEFAULT NULL,
  `message_read_at` datetime DEFAULT NULL,
  `message_subject` varchar(150) DEFAULT NULL,
  `preferred_return` datetime DEFAULT NULL,
  `admin_id` int(11) DEFAULT NULL,
  `availability_snapshot` enum('available','busy','unavailable','away') DEFAULT NULL,
  `status_message_snapshot` varchar(255) DEFAULT NULL,
  `queue_status` enum('pending','resolved','scheduled') DEFAULT NULL,
  `admin_notes` text DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `destination` varchar(100) DEFAULT NULL,
  `time_in` timestamp NOT NULL DEFAULT current_timestamp(),
  `registered_at` datetime DEFAULT NULL,
  `time_out` datetime DEFAULT NULL,
  `date` date DEFAULT NULL,
  `is_alternate` tinyint(1) DEFAULT 0,
  `tracking_reference` char(36) DEFAULT NULL,
  `checkin_reference` char(16) DEFAULT NULL,
  `checkin_status` enum('pending','checked_in','checked_out','cancelled','expired') DEFAULT NULL,
  `keycard_id` int(11) DEFAULT NULL,
  `issued_by` int(11) DEFAULT NULL,
  `issued_at` datetime DEFAULT NULL,
  `status` enum('active','inactive') DEFAULT 'active',
  PRIMARY KEY (`id`),
  UNIQUE KEY `token` (`token`),
  UNIQUE KEY `uq_tracking_reference` (`tracking_reference`),
  UNIQUE KEY `uq_checkin_reference` (`checkin_reference`),
  KEY `keycard_id` (`keycard_id`),
  KEY `idx_queue_status` (`queue_status`),
  KEY `idx_admin_id` (`admin_id`),
  KEY `idx_checkin_status` (`checkin_status`),
  KEY `fk_visitor_issued_by` (`issued_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- --------------------------------------------------------
--
-- Table structure for table `push_subscriptions`
--

CREATE TABLE `push_subscriptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `endpoint_hash` char(64) NOT NULL,
  `endpoint` text NOT NULL,
  `p256dh` varchar(255) NOT NULL,
  `auth` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_push_endpoint_hash` (`endpoint_hash`),
  KEY `idx_push_subscriptions_user` (`user_id`),
  CONSTRAINT `fk_push_subscriptions_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Constraints for dumped tables
--

--
-- Constraints for table `notifications`
--
ALTER TABLE `notifications`
  ADD CONSTRAINT `notifications_ibfk_1`
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
  ON DELETE CASCADE
  ON UPDATE RESTRICT;

--
-- Constraints for table `users`
--
ALTER TABLE `users`
  ADD CONSTRAINT `fk_admin_destination_restrict`
  FOREIGN KEY (`destination_id`)
  REFERENCES `destinations` (`id`)
  ON DELETE RESTRICT
  ON UPDATE RESTRICT;

--
-- Constraints for table `keycards`
--
ALTER TABLE `keycards`
  ADD CONSTRAINT `fk_keycards_destination_restrict`
  FOREIGN KEY (`destination_id`)
  REFERENCES `destinations` (`id`)
  ON DELETE RESTRICT
  ON UPDATE RESTRICT;

--
-- Constraints for table `visitors`
--
ALTER TABLE `visitors`
  ADD CONSTRAINT `fk_visitor_admin`
    FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE RESTRICT,
  ADD CONSTRAINT `fk_visitor_issued_by`
    FOREIGN KEY (`issued_by`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE RESTRICT,
  ADD CONSTRAINT `fk_visitors_keycard_restrict`
    FOREIGN KEY (`keycard_id`) REFERENCES `keycards` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
