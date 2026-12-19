CREATE DATABASE IF NOT EXISTS clinic_db CHARACTER SET utf8mb4;
USE clinic_db;
SET NAMES utf8mb4;

-- 1. doctor 表
CREATE TABLE `doctor` (
    `did` INT AUTO_INCREMENT PRIMARY KEY,
    `doctor_name` VARCHAR(100) NOT NULL,
    UNIQUE KEY `uq_doctor_name` (`doctor_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `doctor` (`doctor_name`) VALUES
('陳大醫'),
('林小華'),
('王醫師');

-- 2. patient 表
CREATE TABLE `patient` (
    `pid` INT AUTO_INCREMENT PRIMARY KEY,
    `patient_name` VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `patient` (`patient_name`) VALUES
('張三'),
('李四'),
('王五');

-- 3. medicine 表
CREATE TABLE `medicine` (
    `mid` INT AUTO_INCREMENT PRIMARY KEY,
    `medicine_name` VARCHAR(100) NOT NULL,
    `unit_price` INT NOT NULL,
    `is_nhi` TINYINT(1) NOT NULL DEFAULT 1,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `medicine` (`medicine_name`, `unit_price`, `is_nhi`, `is_active`) VALUES
('普拿疼', 50, 1, 1),
('美洛昔康', 120, 1, 1),
('維生素C', 80, 0, 1);

-- 4. work_schedule 表
CREATE TABLE `work_schedule` (
    `schedule_id` INT AUTO_INCREMENT PRIMARY KEY,
    `did` INT NOT NULL,
    `shift` VARCHAR(50) NOT NULL,
    `work_date` DATE NOT NULL,
    `max_quota` INT NOT NULL DEFAULT 20,
    FOREIGN KEY (`did`) REFERENCES `doctor`(`did`),
    UNIQUE KEY `uq_doctor_date_shift` (`did`, `work_date`, `shift`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `work_schedule` (`did`, `shift`, `work_date`, `max_quota`) VALUES
(1, '上午', '2026-12-18', 20),
(1, '下午', '2026-12-18', 20),
(2, '上午', '2026-12-19', 20),
(3, '晚上', '2026-12-20', 5);

-- 5. medical_record 表
CREATE TABLE `medical_record` (
    `rid` INT AUTO_INCREMENT PRIMARY KEY,
    `pid` INT NOT NULL,
    `did` INT NOT NULL,
    `reg_fee` INT NOT NULL DEFAULT 0,
    `copay_fee` INT NOT NULL DEFAULT 0,
    `total_amount` INT NOT NULL DEFAULT 0,
    FOREIGN KEY (`pid`) REFERENCES `patient`(`pid`),
    FOREIGN KEY (`did`) REFERENCES `doctor`(`did`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `medical_record` (`pid`, `did`, `reg_fee`, `copay_fee`, `total_amount`) VALUES
(1, 1, 150, 0, 150),
(2, 2, 150, 0, 150),
(3, 1, 150, 800, 950);

-- 6. prescription_detail 表
CREATE TABLE `prescription_detail` (
    `rid` INT NOT NULL,
    `mid` INT NOT NULL,
    `snapshot_price` INT NOT NULL,
    `quantity` INT NOT NULL,
    `dosage` VARCHAR(100) NOT NULL,
    PRIMARY KEY (`rid`, `mid`),
    FOREIGN KEY (`rid`) REFERENCES `medical_record`(`rid`),
    FOREIGN KEY (`mid`) REFERENCES `medicine`(`mid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `prescription_detail` (`rid`, `mid`, `snapshot_price`, `quantity`, `dosage`) VALUES
(1, 1, 50, 3, '一日三次 飯後'),
(1, 2, 120, 2, '一日兩次 飯後'),
(2, 1, 50, 5, '一日三次 飯後'),
(3, 3, 80, 10, '一日一次 睡前');

-- 7. appointment 表
CREATE TABLE `appointment` (
    `pid` INT NOT NULL,
    `schedule_id` INT NOT NULL,
    PRIMARY KEY (`pid`, `schedule_id`),
    FOREIGN KEY (`pid`) REFERENCES `patient`(`pid`),
    FOREIGN KEY (`schedule_id`) REFERENCES `work_schedule`(`schedule_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `appointment` (`pid`, `schedule_id`) VALUES
(1, 1),
(2, 3),
(3, 4),
(1, 2);

-- 8. VIEW: v_patient_appointments
CREATE OR REPLACE VIEW `v_patient_appointments` AS
SELECT
    a.`pid`,
    p.`patient_name`,
    a.`schedule_id`,
    ws.`did`,
    d.`doctor_name`,
    ws.`work_date`,
    ws.`shift`
FROM `appointment` a
JOIN `patient` p ON a.`pid` = p.`pid`
JOIN `work_schedule` ws ON a.`schedule_id` = ws.`schedule_id`
JOIN `doctor` d ON ws.`did` = d.`did`;

-- 9. VIEW: v_doctor_schedules
CREATE OR REPLACE VIEW `v_doctor_schedules` AS
SELECT
    ws.`schedule_id`,
    ws.`did`,
    d.`doctor_name`,
    ws.`work_date`,
    ws.`shift`,
    ws.`max_quota`,
    COUNT(a.`pid`) AS `booked_count`,
    (ws.`max_quota` - COUNT(a.`pid`)) AS `remaining_quota`
FROM `work_schedule` ws
JOIN `doctor` d ON ws.`did` = d.`did`
LEFT JOIN `appointment` a ON ws.`schedule_id` = a.`schedule_id`
GROUP BY ws.`schedule_id`, ws.`did`, d.`doctor_name`, ws.`work_date`, ws.`shift`, ws.`max_quota`;

-- 10. VIEW: v_medical_records
CREATE OR REPLACE VIEW `v_medical_records` AS
SELECT
    mr.`rid`,
    mr.`pid`,
    p.`patient_name`,
    mr.`did`,
    d.`doctor_name`,
    mr.`reg_fee`,
    mr.`copay_fee`,
    mr.`total_amount`
FROM `medical_record` mr
JOIN `patient` p ON mr.`pid` = p.`pid`
JOIN `doctor` d ON mr.`did` = d.`did`;

-- 11. VIEW: v_prescription_details
CREATE OR REPLACE VIEW `v_prescription_details` AS
SELECT
    pd.`rid`,
    pd.`mid`,
    m.`medicine_name`,
    mr.`pid`,
    p.`patient_name`,
    mr.`did`,
    d.`doctor_name`,
    pd.`snapshot_price`,
    pd.`quantity`,
    pd.`dosage`,
    m.`is_nhi`,
    CASE
        WHEN m.`is_nhi` = 1 THEN 0
        ELSE pd.`snapshot_price` * pd.`quantity`
    END AS `line_copay`
FROM `prescription_detail` pd
JOIN `medical_record` mr ON pd.`rid` = mr.`rid`
JOIN `patient` p ON mr.`pid` = p.`pid`
JOIN `doctor` d ON mr.`did` = d.`did`
JOIN `medicine` m ON pd.`mid` = m.`mid`;

-- 12. VIEW: v_medicines
CREATE OR REPLACE VIEW `v_medicines` AS
SELECT
    `mid`,
    `medicine_name`,
    `unit_price`,
    `is_nhi`,
    `is_active`
FROM `medicine`;