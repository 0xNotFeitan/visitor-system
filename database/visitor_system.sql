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
  `id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `range_start` int(11) NOT NULL,
  `range_end` int(11) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `destinations`
--

INSERT INTO `destinations` (`id`, `name`, `range_start`, `range_end`) VALUES
(1, 'Director\'s Office', 100, 119),
(2, 'ITeMS Board Secretariat', 200, 219),
(3, 'Gaming Hub', 300, 319),
(4, 'NelFund Support', 400, 419),
(5, 'Directorate\'s', 500, 519);


-- --------------------------------------------------------

--
-- Table structure for table `keycards`
--

CREATE TABLE `keycards` (
  `id` int(11) NOT NULL,
  `card_number` int(11) NOT NULL,
  `destination_id` int(11) NOT NULL,
  `is_assigned` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `keycards`
--

INSERT INTO `keycards` (`id`, `card_number`, `destination_id`, `is_assigned`) VALUES
(178, 400, 4, 0),
(179, 401, 4, 0),
(180, 402, 4, 0),
(181, 403, 4, 0),
(182, 404, 4, 0),
(183, 405, 4, 0),
(184, 406, 4, 0),
(185, 407, 4, 0),
(186, 408, 4, 0),
(187, 409, 4, 0),
(188, 410, 4, 0),
(189, 411, 4, 0),
(190, 412, 4, 0),
(191, 413, 4, 0),
(192, 414, 4, 0),
(193, 415, 4, 0),
(194, 416, 4, 0),
(195, 417, 4, 0),
(196, 418, 4, 0),
(197, 419, 4, 0),
(198, 200, 2, 0),
(199, 201, 2, 0),
(200, 202, 2, 0),
(201, 203, 2, 0),
(202, 204, 2, 0),
(203, 205, 2, 0),
(204, 206, 2, 0),
(205, 207, 2, 0),
(206, 208, 2, 0),
(207, 209, 2, 0),
(208, 210, 2, 0),
(209, 211, 2, 0),
(210, 212, 2, 0),
(211, 213, 2, 0),
(212, 214, 2, 0),
(213, 215, 2, 0),
(214, 216, 2, 0),
(215, 217, 2, 0),
(216, 218, 2, 0),
(217, 219, 2, 0),
(218, 100, 1, 0),
(219, 101, 1, 0),
(220, 102, 1, 0),
(221, 103, 1, 0),
(222, 104, 1, 0),
(223, 105, 1, 0),
(224, 106, 1, 0),
(225, 107, 1, 0),
(226, 108, 1, 0),
(227, 109, 1, 0),
(228, 110, 1, 0),
(229, 111, 1, 0),
(230, 112, 1, 0),
(231, 113, 1, 0),
(232, 114, 1, 0),
(233, 115, 1, 0),
(234, 116, 1, 0),
(235, 117, 1, 0),
(236, 118, 1, 0),
(237, 119, 1, 0),
(238, 500, 5, 0),
(239, 501, 5, 0),
(240, 502, 5, 0),
(241, 503, 5, 0),
(242, 504, 5, 0),
(243, 505, 5, 0),
(244, 506, 5, 0),
(245, 507, 5, 0),
(246, 508, 5, 0),
(247, 509, 5, 0),
(248, 510, 5, 0),
(249, 511, 5, 0),
(250, 512, 5, 0),
(251, 513, 5, 0),
(252, 514, 5, 0),
(253, 515, 5, 0),
(254, 516, 5, 0),
(255, 517, 5, 0),
(256, 518, 5, 0),
(257, 519, 5, 0),
(258, 300, 3, 0),
(259, 301, 3, 0),
(260, 302, 3, 0),
(261, 303, 3, 0),
(262, 304, 3, 0),
(263, 305, 3, 0),
(264, 306, 3, 0),
(265, 307, 3, 0),
(266, 308, 3, 0),
(267, 309, 3, 0),
(268, 310, 3, 0),
(269, 311, 3, 0),
(270, 312, 3, 0),
(271, 313, 3, 0),
(272, 314, 3, 0),
(273, 315, 3, 0),
(274, 316, 3, 0),
(275, 317, 3, 0),
(276, 318, 3, 0),
(277, 319, 3, 0);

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
  `id` int(11) NOT NULL,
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
  `status` enum('active','inactive') DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



-- Indexes for dumped tables
--

--
-- Indexes for table `destinations`
--
ALTER TABLE `destinations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `name` (`name`);

--
-- Indexes for table `keycards`
--
ALTER TABLE `keycards`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `card_number` (`card_number`),
  ADD KEY `destination_id` (`destination_id`);

--
-- Indexes for table `visitors`
--
ALTER TABLE `visitors`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `token` (`token`),
  ADD UNIQUE KEY `uq_tracking_reference` (`tracking_reference`),
  ADD UNIQUE KEY `uq_checkin_reference` (`checkin_reference`),
  ADD KEY `keycard_id` (`keycard_id`),
  ADD KEY `idx_queue_status` (`queue_status`),
  ADD KEY `idx_admin_id` (`admin_id`),
  ADD KEY `idx_checkin_status` (`checkin_status`),
  ADD KEY `fk_visitor_issued_by` (`issued_by`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `destinations`
--
ALTER TABLE `destinations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `keycards`
--
ALTER TABLE `keycards`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=278;

--
-- AUTO_INCREMENT for table `visitors`
--
ALTER TABLE `visitors`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
--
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
