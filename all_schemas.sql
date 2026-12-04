-- MariaDB dump 10.19  Distrib 10.4.32-MariaDB, for Win64 (AMD64)
--
-- Host: localhost    Database: tuition_system
-- ------------------------------------------------------
-- Server version	10.4.32-MariaDB

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `admission_requests`
--

DROP TABLE IF EXISTS `admission_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `admission_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `batch_id` int(11) NOT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `admin_remarks` text DEFAULT NULL,
  `requested_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `admission_requests`
--

LOCK TABLES `admission_requests` WRITE;
/*!40000 ALTER TABLE `admission_requests` DISABLE KEYS */;
INSERT INTO `admission_requests` VALUES (1,1,2,'approved','Approved by teacher','2026-05-26 17:59:14'),(2,1,1,'approved','Approved by teacher','2026-12-02 18:19:38');
/*!40000 ALTER TABLE `admission_requests` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `ai_chat_logs`
--

DROP TABLE IF EXISTS `ai_chat_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ai_chat_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `user_role` varchar(20) DEFAULT 'guest',
  `user_name` varchar(100) DEFAULT 'Guest',
  `user_message` text DEFAULT NULL,
  `bot_response` text DEFAULT NULL,
  `provider` varchar(50) DEFAULT 'groq',
  `model` varchar(100) DEFAULT NULL,
  `status` enum('success','error') DEFAULT 'success',
  `error_message` text DEFAULT NULL,
  `latency_ms` int(11) DEFAULT 0,
  `tokens_used` int(11) DEFAULT 0,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `ai_chat_logs`
--

LOCK TABLES `ai_chat_logs` WRITE;
/*!40000 ALTER TABLE `ai_chat_logs` DISABLE KEYS */;
INSERT INTO `ai_chat_logs` VALUES (1,NULL,'guest','Guest','Explain quantum computing in 2 sentences','Quantum computing harnesses quantum bits (qubits) that can exist in superposition and become entangled, letting a processor explore many possible states at once. This parallelism lets it solve certain tasks—such as large‑number factorization or quantum‑system simulation—far more efficiently than classical computers.','groq','openai/gpt-oss-120b','success',NULL,1080,757,'::1','2026-11-16 18:31:33'),(2,1,'student','TestStudent','What is 15 + 27?','**Answer:**  \n\\(15 + 27 = 42\\)\n\nNice work! If you have any more math problems or need help with a different subject, just let me know. 😊','groq','openai/gpt-oss-120b','success',NULL,720,612,'','2026-11-16 18:35:40'),(3,3,'student','Demo Student','hii','**Hello, Demo Student! 👋**\n\nWelcome back to EduSys. How can I help you today?\n\n- Need help with a **subject doubt** or **homework**? (Math, Physics, Chemistry, Biology, CS, English, Social Sciences)  \n- Want to **join a live class**, watch a **recorded lecture**, or **download notes**?  \n- Looking to **submit an assignment**, check your **attendance**, or take an **online test**?  \n- Interested in finding a **new tutor** through the **Tuition Finder**?\n\nJust let me know what you need, and I’ll guide you right away! 😊','groq','openai/gpt-oss-120b','success',NULL,651,694,'::1','2026-11-16 19:12:06'),(4,NULL,'guest','Guest','Say hello','**Hello and welcome to EduSys!** 🎉  \n\nI’m EduBot, here to help you explore our tuition & learning platform. Feel free to ask any questions or let me know how I can assist you today!','groq','openai/gpt-oss-120b','success',NULL,783,572,'::1','2026-11-16 19:20:53'),(5,NULL,'guest','Guest','Say hello','**Hello and welcome to EduSys!** 🎉  \n\nI’m EduBot, here to help you get started and make the most of our learning platform.\n\n### Quick Overview of What You’ll Find\n\n- **Live Classrooms** – Join interactive video lessons with screen sharing, whiteboard, real‑time doubt clearing, and automatic attendance.  \n  `live_class_room.php`\n- **Recorded Classes** – Replay any past lecture instantly.  \n  `recorded_classes.php`\n- **Study Materials** – Access notes, PDFs, and resources uploaded by teachers.  \n  `student/materials.php` / `teacher/materials.php`\n- **Assignments & Exams** – Submit homework, take MCQ quizzes, and see instant scores.  \n  `student/assignments.php` / `teacher/assignments.php`  \n  `student/tests.php` / `teacher/exams.php`\n- **Tuition Finder** – Locate verified tutors for online or home tutoring.  \n  `student/tuition-finder.php`\n- **Automated Attendance** – Your presence is logged automatically during live sessions.\n\n### Ready to Join?\n\n1. **Choose your role** – Student, Teacher, or Parent.  \n2. **Go to the registration page:**  \n   ```text\n   https://www.edusys.com/register.php\n   ```\n3. Fill in the required details and submit. You’ll receive a confirmation email with a link to set your password.\n\nAfter registering, you’ll land on your **Dashboard** where you can:\n\n- Click **Live Classes** to join upcoming sessions.  \n- Open **Recorded Classes** for any past lectures.  \n- Browse **Materials**, **Assignments**, and **Tests** under the respective tabs.  \n- Use **Tuition Finder** to search for a tutor that fits your needs.\n\nIf you have any questions or need help navigating a specific feature, just let me know—I’m happy to guide you!','groq','openai/gpt-oss-120b','success',NULL,1127,912,'::1','2026-11-16 19:20:55'),(6,NULL,'guest','Guest','What is EduSys?','**Welcome to EduSys!** 🎓  \n\nEduSys is an all‑in‑one **online tuition & learning platform** that brings teachers, students, and parents together in a single, easy‑to‑use environment. Whether you’re looking to attend live lessons, catch up on recordings, download study material, or find a tutor, EduSys has you covered.\n\n### Core Features\n\n| Feature | What You Get |\n|---------|--------------|\n| **Live Video Classrooms** | Real‑time video/audio, screen sharing, whiteboard, instant doubt‑clearing, and automatic attendance. |\n| **Recorded Class Replays** | Every lecture is saved and can be streamed instantly from the *Recorded Classes* section. |\n| **Curated Study Materials** | PDFs, notes, and presentations uploaded by teachers (accessible via `materials.php`). |\n| **Assignments & Grading** | Submit homework, view feedback, and track scores. |\n| **Online Tests & Quizzes** | MCQ‑style exams with instant scoring and analytics. |\n| **Verified Tuition Finder** | Search for qualified tutors for online or home tutoring (`tuition‑finder.php`). |\n| **Automated Attendance** | Attendance is logged automatically for every live session. |\n\n### Getting Started\n\n1. **Register** – Choose the role that fits you and create an account:  \n   ```text\n   https://www.edusys.com/register.php\n   ```  \n   - **Student** – Access live classes, recordings, materials, assignments, tests, and the tuition finder.  \n   - **Teacher** – Host live lessons, upload resources, assign work, and manage exams.  \n   - **Parent** – Monitor your child’s progress, view attendance, and communicate with teachers.\n\n2. **After Registration** – Log in and you’ll land on your **Dashboard**. From there you can:\n   - Click **Live Classes** → join a session now.  \n   - Go to **Recorded Classes** → watch past lectures.  \n   - Open **Materials** → download notes.  \n   - Explore **Tuition Finder** → match with a tutor.\n\nIf you have any specific question—whether it’s about a subject, a feature, or how to navigate a particular page—just let me know! I\'m here to help you make the most of EduSys. 🚀','groq','openai/gpt-oss-120b','success',NULL,1260,998,'::1','2026-11-16 19:24:27'),(7,NULL,'guest','Guest','Hi from student dashboard','**Hello and welcome to EduSys!** 🎉  \n\nIt looks like you’re exploring the student side of the platform – great start! Here’s a quick guide to get you fully set up and make the most of everything EduSys offers.\n\n---\n\n### 🚀 Getting Started\n1. **Create your account** – If you haven’t registered yet, head over to the registration page:  \n   ```text\n   https://edusys.example.com/register.php\n   ```  \n   Choose the role that fits you: **Student**, **Teacher**, or **Parent**.\n\n2. **Log in** – After registration, log in and you’ll land on your personal **Dashboard**.\n\n---\n\n### 📚 Key Features You’ll Find on the Dashboard\n\n| Feature | What It Does | Where to Find It |\n|---------|--------------|------------------|\n| **Live Classroom** | Real‑time video lessons with screen sharing, whiteboard, and instant doubt‑clearing. Attendance is recorded automatically. | `live_class_room.php` – click **Live Classes** |\n| **Recorded Classes** | Replay any past lecture instantly, anytime you need a refresher. | `recorded_classes.php` – click **Recorded Sessions** |\n| **Study Materials** | Download notes, PDFs, and other resources uploaded by teachers. | `student/materials.php` – click **Materials** |\n| **Assignments** | Submit homework, view feedback, and see grades. | `student/assignments.php` – click **Assignments** |\n| **Exams & Quizzes** | Take MCQ tests with instant scoring and detailed results. | `student/tests.php` – click **Tests** |\n| **Tuition Finder** | Search for verified tutors for online or home tutoring. | `student/tuition-finder.php` – click **Find a Tutor** |\n\n---\n\n### ✅ Quick Navigation Tips\n- **Live Classes:** From the Dashboard → **Live Classes** → join the current session or view upcoming schedule.  \n- **Recorded Sessions:** Dashboard → **Recorded Sessions** → select the subject/date you need.  \n- **Materials:** Dashboard → **Materials** → browse by course or topic.  \n- **Assignments & Tests:** Dashboard → **Assignments** / **Tests** → submit or start a quiz with one click.\n\n---\n\n### 🙋‍♀️ Need Help?\n- If you run into any trouble, just type **“Help”** in the chat window or click the **Support** button on the Dashboard.  \n- For academic questions, feel free to ask me directly—I\'m here to explain concepts, solve problems, or point you to the right resource.\n\nEnjoy exploring EduSys, and happy learning! 🚀','groq','openai/gpt-oss-120b','success',NULL,2028,1140,'::1','2026-11-16 19:24:36'),(8,NULL,'guest','Guest','Hi from admin dashboard','**Hello and welcome to EduSys!** 🎉  \n\nIt looks like you’ve landed on the admin‑dashboard page. If you’re just visiting as a guest, here’s a quick tour of what EduSys can do for you and how you can get started:\n\n---\n\n### 🌟 Key Features of EduSys\n- **Live Video Classrooms** – Join real‑time lessons with video, audio, screen sharing, whiteboard, and instant doubt‑clearing. *(Live Classroom: `live_class_room.php`)*\n- **Recorded Class Replays** – Watch any past lecture on demand. *(Recorded Classes: `recorded_classes.php`)*\n- **Study Materials** – Access PDFs, notes, and resources uploaded by teachers. *(Materials: `student/materials.php` / `teacher/materials.php`)*\n- **Assignments & Homework** – Submit work and receive grades. *(Assignments: `student/assignments.php` / `teacher/assignments.php`)*\n- **Online Tests & Quizzes** – Take MCQ exams with instant scoring. *(Exams: `student/tests.php` / `teacher/exams.php`)*\n- **Verified Tuition Finder** – Search for qualified tutors for online or home tutoring. *(Tuition Finder: `student/tuition-finder.php`)*\n\n---\n\n### 🚀 Get Started – Register Your Role\nTo unlock all these tools, create an account that matches your role:\n\n| Role | What You’ll Get | Registration Link |\n|------|----------------|-------------------|\n| **Student** | Access live classes, recordings, materials, assignments, tests, and tuition finder. | `register.php?role=student` |\n| **Teacher** | Host live sessions, upload materials, assign homework, create exams, and manage attendance. | `register.php?role=teacher` |\n| **Parent** | Monitor your child’s progress, view recordings, and communicate with teachers. | `register.php?role=parent` |\n\n**How to register:**  \n1. Open the registration page (click the link above or navigate to `register.php`).  \n2. Choose **Student**, **Teacher**, or **Parent**.  \n3. Fill in your details and submit.  \n4. You’ll receive a confirmation email with a link to set your password.\n\n---\n\n### 📂 Quick Navigation Tips (once you’re logged in)\n\n- **Live Classes:** Dashboard → **Live Classes** → `live_class_room.php`\n- **Recorded Lectures:** Dashboard → **Recorded Classes** → `recorded_classes.php`\n- **Materials:** Dashboard → **Materials** → `student/materials.php` (or `teacher/materials.php`)\n- **Assignments:** Dashboard → **Assignments** → `student/assignments.php`\n- **Exams/Tests:** Dashboard → **Tests** → `student/tests.php`\n- **Find a Tutor:** Dashboard → **Tuition Finder** → `student/tuition-finder.php`\n\n---\n\nIf you have any specific question—whether it’s about using a feature, registering, or anything else—just let me know! I’m here to help. 😊','groq','openai/gpt-oss-120b','success',NULL,1905,1216,'::1','2026-11-16 19:24:45'),(9,1,'admin','System Admin','hi','**Hello and welcome to EduSys!** 🎉  \n\nI’m EduBot, here to help you get the most out of our tuition & learning platform.\n\n### Quick Overview of What You Can Do\n\n- **Live Video Classrooms** – Join real‑time lessons with video, audio, screen‑share, whiteboard, and automatic attendance.  \n- **Recorded Class Replays** – Watch any past lecture instantly.  \n- **Study Materials** – Access PDFs, notes, and slide decks uploaded by teachers.  \n- **Assignments & Exams** – Submit homework, take MCQ quizzes, and see instant scores.  \n- **Tuition Finder** – Search for verified tutors for online or home tutoring.\n\n### Getting Started\n\nIf you haven’t created an account yet, you can register as:\n\n- **Student** – Access classes, materials, tests, and the tuition finder.  \n- **Teacher** – Upload lessons, manage assignments, and run live sessions.  \n- **Parent** – Monitor your child’s progress and attendance.\n\n**Register here:** `register.php`\n\n---\n\n### How to Navigate\n\n1. **Log in** → you’ll land on your **Dashboard**.  \n2. From the dashboard, click any of the tiles:\n   - **Live Classes** → `live_class_room.php`\n   - **Recorded Classes** → `recorded_classes.php`\n   - **Materials** → `student/materials.php` (or `teacher/materials.php` for teachers)\n   - **Assignments** → `student/assignments.php`\n   - **Tests** → `student/tests.php`\n   - **Tuition Finder** → `student/tuition-finder.php`\n\n---\n\n**What would you like to explore first?** Feel free to ask about a specific feature, a subject doubt, or anything else you need! 😊','groq','openai/gpt-oss-120b','success',NULL,1071,1051,'::1','2026-11-16 19:25:09'),(10,NULL,'guest','Guest','Tell me 3 benefits of online tuition','**Welcome to EduSys, Guest!** 🎉  \n\nHere are **three key benefits of online tuition** that our platform delivers:\n\n| # | Benefit | How EduSys makes it happen |\n|---|---------|----------------------------|\n| 1️⃣ | **Flexibility & Convenience** | Attend live video classes from any device, anytime you’re free. All sessions are also recorded (`recorded_classes.php`) so you can replay them whenever it fits your schedule. |\n| 2️⃣ | **Personalised, Interactive Learning** | Real‑time doubt clearing with video/audio, screen‑share, and a virtual whiteboard in the **Live Classroom** (`live_class_room.php`). Teachers can give instant feedback on assignments and quizzes. |\n| 3️⃣ | **Comprehensive Resources & Tracking** | All study notes, PDFs, and practice tests are organized in the **Materials** and **Exams** sections (`student/materials.php`, `student/tests.php`). Automated attendance and performance analytics let you (or your parents) see progress at a glance. |\n\n---\n\n### Want to explore more?\n1. **Register** as a Student, Teacher, or Parent → `register.php`  \n2. After logging in, go to your **Dashboard** and click on:\n   - **Live Classes** → join a session now  \n   - **Recorded Classes** → watch past lectures  \n   - **Materials** → download notes & PDFs  \n   - **Tuition Finder** (`student/tuition-finder.php`) → discover verified tutors for extra help  \n\nFeel free to ask if you need any step‑by‑step help or have other questions! 🚀','groq','openai/gpt-oss-120b','success',NULL,2520,869,'::1','2026-11-16 19:26:05'),(11,NULL,'guest','Guest','How do I login?','**Welcome to EduSys!** 🎓  \n\nTo log in to your account:\n\n1. Open the **Login** page:  \n   ```text\n   https://www.edusys.com/login.php\n   ```\n2. Enter the **email address** you used when you registered and your **password**.  \n3. Click **“Sign In”**.\n\nIf you don’t have an account yet, you can create one now:\n\n- **Students** → `register.php?type=student`  \n- **Teachers** → `register.php?type=teacher`  \n- **Parents** → `register.php?type=parent`\n\nAfter registering, return to the login page and sign in with your new credentials.  \n\nOnce logged in, you’ll see your **Dashboard** where you can:\n\n- **Live Classes** – join video lessons in real time  \n- **Recorded Classes** – watch past lectures  \n- **Materials** – access notes and PDFs  \n- **Assignments / Exams** – submit work and take quizzes  \n- **Tuition Finder** – locate tutors (students only)\n\nIf you run into any trouble (forgot password, account not activated, etc.), just let me know and I’ll help you out!','groq','openai/gpt-oss-120b','success',NULL,1063,786,'::1','2026-11-16 19:26:12'),(12,NULL,'guest','Guest','How to manage batches?','**Welcome to EduSys, Guest!** 🎉  \n\nYou’re looking to manage **batches** (groups of students for a particular subject or class). Here’s a quick guide on how to do it once you’re logged in.\n\n---\n\n## 1️⃣ Register / Log In\n- **Students, Teachers, or Parents** can create an account at:  \n  ```text\n  https://edusys.com/register.php\n  ```\n- Choose the role that best fits you.  \n  *Teachers* will have access to batch management tools.\n\n## 2️⃣ Access the Teacher Dashboard\n1. After logging in, you’ll land on your **Dashboard**.  \n2. In the left‑hand menu click **“Batches”** (or **“Batch Management”**).\n\n## 3️⃣ Create a New Batch\n| Step | Action |\n|------|--------|\n| **a.** | Click **“Add New Batch”**. |\n| **b.** | Fill in the details: <br>• **Batch Name** (e.g., *Math‑Grade‑10‑A*) <br>• **Subject** <br>• **Class Timing** (days & time) <br>• **Maximum Students** |\n| **c.** | Choose the **Start / End Dates** for the batch. |\n| **d.** | Click **“Save”**. The batch now appears in your list. |\n\n## 4️⃣ Enroll Students into the Batch\n1. Open the batch you just created.  \n2. Click **“Add Students”** → you can:  \n   - **Search by name / email** and tick the boxes, or  \n   - **Upload a CSV** file with student IDs (use the template provided).  \n3. Press **“Enroll”**. Students will receive an invitation email.\n\n## 5️⃣ Schedule Live Classes for the Batch\n- Go to **Live Classroom → “Schedule Class”**.  \n- Select the **Batch** from the dropdown, set the **date & time**, and click **“Create”**.  \n- The class will automatically appear in the **Live Classes** list for all batch members, and attendance will be recorded.\n\n## 6️⃣ Manage Existing Batches\n- **Edit**: Click the pencil icon next to a batch to change timing, capacity, etc.  \n- **Delete**: Use the trash icon (only if no students are enrolled).  \n- **View Reports**: Click **“Analytics”** to see attendance, test scores, and material downloads for that batch.\n\n---\n\n### Quick Navigation Cheat‑Sheet (after login)\n\n```text\nDashboard\n ├─ Live Classroom → Schedule / Join\n ├─ Batches (Create / Edit / Enroll)\n ├─ Recorded Classes\n ├─ Materials\n ├─ Assignments\n ├─ Exams\n └─ Tuition Finder\n```\n\n---\n\n**Need more help?**  \n- Click the **“Help”** icon at the bottom‑right of any page for live chat with EduBot.  \n- Or reply here and I’ll walk you through any step.\n\nHappy teaching (or learning) on EduSys! 🚀','groq','openai/gpt-oss-120b','success',NULL,1924,1277,'::1','2026-11-16 19:26:21'),(13,3,'student','Demo Student','hi','Hey there, Demo Student! 👋  \n\nWhat can I help you with today?\n\n- A question from a subject (Math, Physics, Chemistry, Biology, CS, English, Social Sciences)?  \n- Want to join a **live class** or watch a **recorded lecture**?  \n- Need to **download notes**, **submit an assignment**, check **attendance**, or take a **test**?  \n- Looking for a new tutor through the **Tuition Finder**?\n\nJust let me know, and I’ll guide you right away! 😊','groq','openai/gpt-oss-120b','success',NULL,1072,1198,'::1','2026-12-02 13:06:28');
/*!40000 ALTER TABLE `ai_chat_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `ai_predictions`
--

DROP TABLE IF EXISTS `ai_predictions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ai_predictions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `prediction_type` varchar(50) NOT NULL DEFAULT 'performance',
  `predicted_value` varchar(100) NOT NULL,
  `confidence_score` decimal(5,2) NOT NULL DEFAULT 0.00,
  `factors` text DEFAULT NULL,
  `generated_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_student_type` (`student_id`,`prediction_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `ai_predictions`
--

LOCK TABLES `ai_predictions` WRITE;
/*!40000 ALTER TABLE `ai_predictions` DISABLE KEYS */;
/*!40000 ALTER TABLE `ai_predictions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `ai_settings`
--

DROP TABLE IF EXISTS `ai_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ai_settings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(60) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB AUTO_INCREMENT=29 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `ai_settings`
--

LOCK TABLES `ai_settings` WRITE;
/*!40000 ALTER TABLE `ai_settings` DISABLE KEYS */;
INSERT INTO `ai_settings` VALUES (1,'active_provider','groq','2026-11-16 19:15:39'),(2,'is_enabled','1','2026-11-16 19:15:39'),(3,'temperature','0.7','2026-11-16 19:15:39'),(4,'max_tokens','800','2026-11-16 19:15:39'),(5,'groq_api_key','','2026-11-16 19:15:39'),(6,'groq_model','openai/gpt-oss-120b','2026-11-16 19:15:39'),(7,'gemini_api_key','','2026-11-16 19:15:39'),(8,'gemini_model','gemini-1.5-flash','2026-11-16 19:15:39'),(9,'deepseek_api_key','','2026-11-16 19:15:39'),(10,'deepseek_model','deepseek-chat','2026-11-16 19:15:39'),(11,'openai_api_key','','2026-11-16 19:15:39'),(12,'openai_model','gpt-4o-mini','2026-11-16 19:15:39'),(13,'custom_api_url','','2026-11-16 19:15:39'),(14,'system_prompt','You are \'EduBot\', the intelligent and helpful AI assistant for the EduSys tuition & learning management platform.\r\nHelp students with academic questions and help users navigate the platform with polite, encouraging answers.','2026-11-16 19:15:39');
/*!40000 ALTER TABLE `ai_settings` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `aptitude_results`
--

DROP TABLE IF EXISTS `aptitude_results`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `aptitude_results` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `total_score` int(11) NOT NULL DEFAULT 0,
  `interest_prediction` varchar(255) DEFAULT NULL,
  `scores` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `aptitude_results`
--

LOCK TABLES `aptitude_results` WRITE;
/*!40000 ALTER TABLE `aptitude_results` DISABLE KEYS */;
/*!40000 ALTER TABLE `aptitude_results` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `assignments`
--

DROP TABLE IF EXISTS `assignments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `assignments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `subject_id` int(11) DEFAULT NULL,
  `batch_id` int(11) DEFAULT NULL,
  `due_date` datetime DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `assignments`
--

LOCK TABLES `assignments` WRITE;
/*!40000 ALTER TABLE `assignments` DISABLE KEYS */;
INSERT INTO `assignments` VALUES (1,'Trigonometry Problem Set 1','Solve exercises 1 to 15 from Chapter 4.',1,3,'2026-12-07 23:59:00',NULL,4,'2026-12-02 18:12:37'),(2,'Laws of Motion Lab Report','Submit numerical calculations for friction.',2,4,'2026-12-09 23:59:00',NULL,5,'2026-12-02 18:12:37'),(3,'Build a Python Calculator','Create a CLI calculator script using functions.',5,6,'2026-12-06 23:59:00',NULL,7,'2026-12-02 18:12:37'),(4,'Organic Nomenclature Quiz','Name all 20 given IUPAC compounds.',3,5,'2026-12-08 23:59:00',NULL,6,'2026-12-02 18:12:37'),(5,'aaaaa','',NULL,1,'2026-12-02 23:58:00','',2,'2026-12-02 18:28:30');
/*!40000 ALTER TABLE `assignments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `attendance`
--

DROP TABLE IF EXISTS `attendance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `batch_id` int(11) DEFAULT NULL,
  `date` date NOT NULL,
  `status` enum('present','absent','late') DEFAULT 'present',
  `marked_by` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `student_id` (`student_id`),
  CONSTRAINT `attendance_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=34 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `attendance`
--

LOCK TABLES `attendance` WRITE;
/*!40000 ALTER TABLE `attendance` DISABLE KEYS */;
INSERT INTO `attendance` VALUES (1,1,2,'2026-05-26','present',2,NULL,'2026-05-26 18:14:08'),(2,2,3,'2026-12-01','present',4,NULL,'2026-12-02 18:12:37'),(3,2,3,'2026-11-30','present',4,NULL,'2026-12-02 18:12:37'),(4,2,3,'2026-11-29','absent',4,NULL,'2026-12-02 18:12:37'),(5,2,3,'2026-11-28','present',4,NULL,'2026-12-02 18:12:37'),(6,3,4,'2026-12-01','present',5,NULL,'2026-12-02 18:12:37'),(7,3,4,'2026-11-30','present',5,NULL,'2026-12-02 18:12:37'),(8,3,4,'2026-11-29','present',5,NULL,'2026-12-02 18:12:37'),(9,3,4,'2026-11-28','present',5,NULL,'2026-12-02 18:12:37'),(10,4,3,'2026-12-01','present',4,NULL,'2026-12-02 18:12:37'),(11,4,3,'2026-11-30','present',4,NULL,'2026-12-02 18:12:37'),(12,4,3,'2026-11-29','absent',4,NULL,'2026-12-02 18:12:37'),(13,4,3,'2026-11-28','present',4,NULL,'2026-12-02 18:12:37'),(14,5,4,'2026-12-01','present',5,NULL,'2026-12-02 18:12:37'),(15,5,4,'2026-11-30','present',5,NULL,'2026-12-02 18:12:37'),(16,5,4,'2026-11-29','present',5,NULL,'2026-12-02 18:12:37'),(17,5,4,'2026-11-28','present',5,NULL,'2026-12-02 18:12:37'),(18,6,5,'2026-12-01','present',6,NULL,'2026-12-02 18:12:37'),(19,6,5,'2026-11-30','present',6,NULL,'2026-12-02 18:12:37'),(20,6,5,'2026-11-29','absent',6,NULL,'2026-12-02 18:12:37'),(21,6,5,'2026-11-28','present',6,NULL,'2026-12-02 18:12:37'),(22,7,5,'2026-12-01','present',6,NULL,'2026-12-02 18:12:37'),(23,7,5,'2026-11-30','present',6,NULL,'2026-12-02 18:12:37'),(24,7,5,'2026-11-29','present',6,NULL,'2026-12-02 18:12:37'),(25,7,5,'2026-11-28','present',6,NULL,'2026-12-02 18:12:37'),(26,8,6,'2026-12-01','present',7,NULL,'2026-12-02 18:12:37'),(27,8,6,'2026-11-30','present',7,NULL,'2026-12-02 18:12:37'),(28,8,6,'2026-11-29','absent',7,NULL,'2026-12-02 18:12:37'),(29,8,6,'2026-11-28','present',7,NULL,'2026-12-02 18:12:37'),(30,9,3,'2026-12-01','present',4,NULL,'2026-12-02 18:12:37'),(31,9,3,'2026-11-30','present',4,NULL,'2026-12-02 18:12:37'),(32,9,3,'2026-11-29','present',4,NULL,'2026-12-02 18:12:37'),(33,9,3,'2026-11-28','present',4,NULL,'2026-12-02 18:12:37');
/*!40000 ALTER TABLE `attendance` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `batch_students`
--

DROP TABLE IF EXISTS `batch_students`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `batch_students` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `batch_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `enrolled_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `batch_id` (`batch_id`),
  KEY `student_id` (`student_id`),
  CONSTRAINT `batch_students_ibfk_1` FOREIGN KEY (`batch_id`) REFERENCES `batches` (`id`) ON DELETE CASCADE,
  CONSTRAINT `batch_students_ibfk_2` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=33 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `batch_students`
--

LOCK TABLES `batch_students` WRITE;
/*!40000 ALTER TABLE `batch_students` DISABLE KEYS */;
INSERT INTO `batch_students` VALUES (5,2,1,'2026-05-26 17:59:35'),(6,3,2,'2026-12-02 18:12:37'),(7,4,2,'2026-12-02 18:12:37'),(8,6,2,'2026-12-02 18:12:37'),(9,4,3,'2026-12-02 18:12:37'),(10,5,3,'2026-12-02 18:12:37'),(11,10,3,'2026-12-02 18:12:37'),(12,3,4,'2026-12-02 18:12:37'),(13,7,4,'2026-12-02 18:12:37'),(14,8,4,'2026-12-02 18:12:37'),(15,4,5,'2026-12-02 18:12:37'),(16,6,5,'2026-12-02 18:12:37'),(17,10,5,'2026-12-02 18:12:37'),(18,5,6,'2026-12-02 18:12:37'),(19,7,6,'2026-12-02 18:12:37'),(20,10,6,'2026-12-02 18:12:37'),(21,5,7,'2026-12-02 18:12:37'),(22,8,7,'2026-12-02 18:12:37'),(23,9,7,'2026-12-02 18:12:37'),(24,6,8,'2026-12-02 18:12:37'),(25,9,8,'2026-12-02 18:12:37'),(26,10,8,'2026-12-02 18:12:37'),(27,3,9,'2026-12-02 18:12:37'),(28,7,9,'2026-12-02 18:12:37'),(29,10,9,'2026-12-02 18:12:37'),(30,3,1,'2026-12-02 18:12:37'),(31,6,1,'2026-12-02 18:12:37'),(32,1,1,'2026-12-02 18:19:52');
/*!40000 ALTER TABLE `batch_students` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `batches`
--

DROP TABLE IF EXISTS `batches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `batches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `teacher_id` int(11) DEFAULT NULL,
  `subject_id` int(11) DEFAULT NULL,
  `grade` varchar(20) DEFAULT NULL,
  `schedule` text DEFAULT NULL,
  `max_students` int(11) DEFAULT 30,
  `status` enum('active','inactive') DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `teacher_id` (`teacher_id`),
  KEY `subject_id` (`subject_id`),
  CONSTRAINT `batches_ibfk_1` FOREIGN KEY (`teacher_id`) REFERENCES `teachers` (`id`),
  CONSTRAINT `batches_ibfk_2` FOREIGN KEY (`subject_id`) REFERENCES `subjects` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `batches`
--

LOCK TABLES `batches` WRITE;
/*!40000 ALTER TABLE `batches` DISABLE KEYS */;
INSERT INTO `batches` VALUES (1,'Mathematics Batch A',1,6,'10','Mon/Wed 4:00 PM',30,'active','2026-05-26 17:56:36'),(2,'Calculus Advanced Batch',1,6,'12','Tue/Thu 5:00 PM',25,'active','2026-05-26 17:56:36'),(3,'Algebra & Trigonometry Pro',2,1,'10','Mon/Wed/Fri 4:00 PM',30,'active','2026-12-02 18:12:37'),(4,'Physics Mechanics & Optics',3,2,'11','Tue/Thu 5:00 PM',30,'active','2026-12-02 18:12:37'),(5,'Organic & Physical Chemistry',4,3,'12','Mon/Wed 6:00 PM',30,'active','2026-12-02 18:12:37'),(6,'Python & Web Development',5,5,'10','Sat/Sun 10:00 AM',30,'active','2026-12-02 18:12:37'),(7,'English Grammar & Literature',6,4,'10','Tue/Thu 4:00 PM',30,'active','2026-12-02 18:12:37'),(8,'Biology & Genetics Lab',4,6,'11','Wed/Fri 5:30 PM',30,'active','2026-12-02 18:12:37'),(9,'Modern World History',6,7,'10','Sat 2:00 PM',30,'active','2026-12-02 18:12:37'),(10,'Microeconomics & Finance',6,8,'12','Mon/Thu 6:30 PM',30,'active','2026-12-02 18:12:37');
/*!40000 ALTER TABLE `batches` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `bookmarks`
--

DROP TABLE IF EXISTS `bookmarks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `bookmarks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `material_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `material_id` (`material_id`),
  CONSTRAINT `bookmarks_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `bookmarks_ibfk_2` FOREIGN KEY (`material_id`) REFERENCES `study_materials` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `bookmarks`
--

LOCK TABLES `bookmarks` WRITE;
/*!40000 ALTER TABLE `bookmarks` DISABLE KEYS */;
/*!40000 ALTER TABLE `bookmarks` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `complaints`
--

DROP TABLE IF EXISTS `complaints`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `complaints` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `against_user_id` int(11) DEFAULT NULL,
  `subject` varchar(200) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `status` enum('open','in_review','resolved','closed') DEFAULT 'open',
  `admin_response` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `complaints_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `complaints`
--

LOCK TABLES `complaints` WRITE;
/*!40000 ALTER TABLE `complaints` DISABLE KEYS */;
/*!40000 ALTER TABLE `complaints` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `doubts`
--

DROP TABLE IF EXISTS `doubts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `doubts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `subject_id` int(11) DEFAULT NULL,
  `teacher_id` int(11) DEFAULT NULL,
  `title` varchar(200) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `status` enum('open','answered','closed') DEFAULT 'open',
  `answered_by` int(11) DEFAULT NULL,
  `answer` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `student_id` (`student_id`),
  KEY `teacher_id` (`teacher_id`),
  CONSTRAINT `doubts_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`),
  CONSTRAINT `doubts_ibfk_2` FOREIGN KEY (`teacher_id`) REFERENCES `teachers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `doubts`
--

LOCK TABLES `doubts` WRITE;
/*!40000 ALTER TABLE `doubts` DISABLE KEYS */;
/*!40000 ALTER TABLE `doubts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `exams`
--

DROP TABLE IF EXISTS `exams`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `exams` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(200) NOT NULL,
  `subject_id` int(11) DEFAULT NULL,
  `batch_id` int(11) DEFAULT NULL,
  `exam_date` date DEFAULT NULL,
  `total_marks` int(11) DEFAULT 100,
  `pass_marks` int(11) DEFAULT 40,
  `exam_type` enum('unit_test','mid_term','final','practice') DEFAULT 'unit_test',
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `exams`
--

LOCK TABLES `exams` WRITE;
/*!40000 ALTER TABLE `exams` DISABLE KEYS */;
INSERT INTO `exams` VALUES (1,'Mathematics Mid-Term Exam',1,3,'2026-11-22',100,40,'unit_test',4,'2026-12-02 18:12:37'),(2,'Physics Mechanics Unit Test',2,4,'2026-11-27',100,40,'unit_test',5,'2026-12-02 18:12:37'),(3,'Python Basics Assessment',5,6,'2026-12-05',100,40,'unit_test',7,'2026-12-02 18:12:37'),(4,'test',6,1,'2026-12-02',100,40,'unit_test',2,'2026-12-02 18:18:07');
/*!40000 ALTER TABLE `exams` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `feedback`
--

DROP TABLE IF EXISTS `feedback`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `feedback` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `target_user_id` int(11) DEFAULT NULL,
  `target_type` enum('teacher','course','platform') DEFAULT 'platform',
  `rating` int(11) DEFAULT 5,
  `comment` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `feedback_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `feedback`
--

LOCK TABLES `feedback` WRITE;
/*!40000 ALTER TABLE `feedback` DISABLE KEYS */;
/*!40000 ALTER TABLE `feedback` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `fees`
--

DROP TABLE IF EXISTS `fees`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `fees` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `paid_date` date DEFAULT NULL,
  `status` enum('paid','unpaid','partial','overdue') DEFAULT 'unpaid',
  `payment_method` varchar(50) DEFAULT NULL,
  `transaction_id` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `student_id` (`student_id`),
  CONSTRAINT `fees_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `fees`
--

LOCK TABLES `fees` WRITE;
/*!40000 ALTER TABLE `fees` DISABLE KEYS */;
INSERT INTO `fees` VALUES (1,2,3500.00,'Monthly Tuition Fee - Term 1','2026-11-17','2026-11-16','paid','Online','TXN175466E5','2026-12-02 18:12:37'),(2,2,3500.00,'Monthly Tuition Fee - Term 2','2026-12-12',NULL,'unpaid',NULL,NULL,'2026-12-02 18:12:37'),(3,3,3500.00,'Monthly Tuition Fee - Term 1','2026-11-17','2026-11-16','paid','Online','TXNEAC25A37','2026-12-02 18:12:37'),(4,3,3500.00,'Monthly Tuition Fee - Term 2','2026-12-12',NULL,'unpaid',NULL,NULL,'2026-12-02 18:12:37'),(5,4,3500.00,'Monthly Tuition Fee - Term 1','2026-11-17','2026-11-16','paid','Online','TXNA8E17EC5','2026-12-02 18:12:37'),(6,4,3500.00,'Monthly Tuition Fee - Term 2','2026-12-12',NULL,'unpaid',NULL,NULL,'2026-12-02 18:12:37'),(7,5,3500.00,'Monthly Tuition Fee - Term 1','2026-11-17','2026-11-16','paid','Online','TXN995278D3','2026-12-02 18:12:37'),(8,5,3500.00,'Monthly Tuition Fee - Term 2','2026-12-12',NULL,'unpaid',NULL,NULL,'2026-12-02 18:12:37'),(9,6,3500.00,'Monthly Tuition Fee - Term 1','2026-11-17','2026-11-16','paid','Online','TXN2E95E86B','2026-12-02 18:12:37'),(10,6,3500.00,'Monthly Tuition Fee - Term 2','2026-12-12',NULL,'unpaid',NULL,NULL,'2026-12-02 18:12:37'),(11,7,3500.00,'Monthly Tuition Fee - Term 1','2026-11-17','2026-11-16','paid','Online','TXNBD14DF98','2026-12-02 18:12:37'),(12,7,3500.00,'Monthly Tuition Fee - Term 2','2026-12-12',NULL,'unpaid',NULL,NULL,'2026-12-02 18:12:37'),(13,8,3500.00,'Monthly Tuition Fee - Term 1','2026-11-17','2026-11-16','paid','Online','TXN3C51E46E','2026-12-02 18:12:37'),(14,8,3500.00,'Monthly Tuition Fee - Term 2','2026-12-12',NULL,'unpaid',NULL,NULL,'2026-12-02 18:12:37'),(15,9,3500.00,'Monthly Tuition Fee - Term 1','2026-11-17','2026-11-16','paid','Online','TXN90202455','2026-12-02 18:12:37'),(16,9,3500.00,'Monthly Tuition Fee - Term 2','2026-12-12',NULL,'unpaid',NULL,NULL,'2026-12-02 18:12:37');
/*!40000 ALTER TABLE `fees` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `forum_posts`
--

DROP TABLE IF EXISTS `forum_posts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `forum_posts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `content` text NOT NULL,
  `category` varchar(100) DEFAULT 'General',
  `likes` int(11) DEFAULT 0,
  `replies_count` int(11) DEFAULT 0,
  `is_pinned` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `forum_posts_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `forum_posts`
--

LOCK TABLES `forum_posts` WRITE;
/*!40000 ALTER TABLE `forum_posts` DISABLE KEYS */;
INSERT INTO `forum_posts` VALUES (1,3,'Tips for Calculus?','Can anyone share good tips for understanding integration by parts?','Academic',0,0,0,'2026-05-25 15:09:08'),(2,2,'Online class schedule for next week','Sharing the updated schedule for Monday Math class.','Announcements',0,0,0,'2026-05-25 15:09:08');
/*!40000 ALTER TABLE `forum_posts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `forum_replies`
--

DROP TABLE IF EXISTS `forum_replies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `forum_replies` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `post_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `content` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `post_id` (`post_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `forum_replies_ibfk_1` FOREIGN KEY (`post_id`) REFERENCES `forum_posts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `forum_replies_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `forum_replies`
--

LOCK TABLES `forum_replies` WRITE;
/*!40000 ALTER TABLE `forum_replies` DISABLE KEYS */;
/*!40000 ALTER TABLE `forum_replies` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `helpdesk_tickets`
--

DROP TABLE IF EXISTS `helpdesk_tickets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `helpdesk_tickets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `subject` varchar(200) NOT NULL,
  `message` text NOT NULL,
  `status` enum('open','in_progress','resolved','closed') DEFAULT 'open',
  `admin_response` text DEFAULT NULL,
  `priority` enum('low','medium','high') DEFAULT 'medium',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `helpdesk_tickets_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `helpdesk_tickets`
--

LOCK TABLES `helpdesk_tickets` WRITE;
/*!40000 ALTER TABLE `helpdesk_tickets` DISABLE KEYS */;
INSERT INTO `helpdesk_tickets` VALUES (1,3,'Cannot access study materials','I am unable to download the study materials for Mathematics. Please help.','open',NULL,'medium','2026-05-25 15:09:08','2026-05-25 15:09:08'),(2,2,'Salary not yet credited','My salary for March 2026 has not been credited to my account.','open',NULL,'medium','2026-05-25 15:09:08','2026-05-25 15:09:08'),(3,3,'Cannot access study materials','I am unable to download study materials from the materials page.','open',NULL,'medium','2026-05-25 15:09:17','2026-05-25 15:09:17'),(4,2,'Salary payment issue','My salary for March has not been credited yet. Please look into this.','open',NULL,'high','2026-05-25 15:09:17','2026-05-25 15:09:17');
/*!40000 ALTER TABLE `helpdesk_tickets` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `live_attendance`
--

DROP TABLE IF EXISTS `live_attendance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `live_attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `join_time` datetime DEFAULT NULL,
  `leave_time` datetime DEFAULT NULL,
  `duration` int(11) DEFAULT 0 COMMENT 'in seconds',
  `percentage` decimal(5,2) DEFAULT 0.00,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_attendance` (`class_id`,`student_id`),
  KEY `student_id` (`student_id`),
  CONSTRAINT `live_attendance_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `live_classes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `live_attendance_ibfk_2` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `live_attendance`
--

LOCK TABLES `live_attendance` WRITE;
/*!40000 ALTER TABLE `live_attendance` DISABLE KEYS */;
INSERT INTO `live_attendance` VALUES (1,1,1,'2026-05-26 20:51:20','2026-05-26 20:52:59',-12501,-347.25),(2,2,1,'2026-05-26 20:54:53','2026-05-26 20:55:43',-12550,-348.61),(3,4,1,'2026-05-26 22:33:39','2026-05-26 22:37:00',-12399,-344.42),(4,6,1,'2026-05-26 22:37:07','2026-05-26 23:19:04',-10083,-280.08),(5,7,1,'2026-05-26 23:41:01','2026-05-26 23:43:32',-12449,-345.81),(6,8,1,'2026-11-14 11:25:40','2026-11-14 11:25:49',-16191,-449.75),(7,10,1,'2026-11-14 21:32:00','2026-11-14 22:17:12',-13488,-749.33),(8,11,1,'2026-11-14 22:19:29','2026-11-14 22:19:56',-16173,-599.00),(9,12,1,'2026-11-14 22:48:38','2026-11-14 22:48:57',-16181,-449.47),(10,13,1,'2026-11-14 23:15:06','2026-11-14 23:17:01',-16085,-893.61),(11,14,1,'2026-11-15 15:57:06','2026-11-15 15:57:47',-16159,-897.72),(12,16,1,'2026-11-15 17:29:14','2026-11-15 17:29:58',-16156,-448.78),(13,17,1,'2026-11-15 18:48:33','2026-11-15 18:49:05',-16168,-449.11),(14,18,1,'2026-11-15 19:57:55','2026-11-15 19:58:06',-16189,-449.69);
/*!40000 ALTER TABLE `live_attendance` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `live_classes`
--

DROP TABLE IF EXISTS `live_classes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `live_classes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(200) DEFAULT NULL,
  `batch_id` int(11) DEFAULT NULL,
  `teacher_id` int(11) DEFAULT NULL,
  `room_id` varchar(100) DEFAULT NULL,
  `scheduled_at` datetime DEFAULT NULL,
  `duration_minutes` int(11) DEFAULT 60,
  `status` enum('scheduled','live','ended') DEFAULT 'scheduled',
  `recording_url` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `end_time` datetime DEFAULT NULL,
  `start_time` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `room_id` (`room_id`)
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `live_classes`
--

LOCK TABLES `live_classes` WRITE;
/*!40000 ALTER TABLE `live_classes` DISABLE KEYS */;
INSERT INTO `live_classes` VALUES (1,'rtrf',0,1,'room-6a15ba343bd1d','2026-05-26 20:50:00',60,'ended','uploads/recordings/class_1_1779808966.webm','2026-05-26 15:20:20','2026-05-26 20:53:34','2026-05-26 20:50:22'),(2,'ty',0,1,'room-6a15bb19bed85','2026-05-26 20:54:00',60,'ended',NULL,'2026-05-26 15:24:09','2026-05-26 20:55:43','2026-05-26 20:54:23'),(3,'eqwr',0,1,'room-6a15be5f7148b','2026-05-26 21:08:00',60,'ended',NULL,'2026-05-26 15:38:07','2026-05-26 21:08:29','2026-05-26 21:08:09'),(4,'ewr',0,1,'room-6a15c1ca95634','2026-05-26 21:22:00',60,'ended',NULL,'2026-05-26 15:52:42','2026-05-26 23:47:43','2026-05-26 21:22:44'),(5,'rfcfr',0,1,'room-6a15cb3172e57','2026-05-26 22:02:00',60,'ended',NULL,'2026-05-26 16:32:49','2026-05-26 22:06:48','2026-05-26 22:03:01'),(6,'wedrx',0,1,'room-6a15cc4a8f07e','2026-05-26 22:07:00',60,'ended',NULL,'2026-05-26 16:37:30','2026-05-26 23:19:04','2026-05-26 22:07:32'),(7,'uyttth',0,1,'room-6a15dfa0a12d4','2026-05-26 23:29:00',60,'ended',NULL,'2026-05-26 18:00:00','2026-05-26 23:43:32','2026-05-26 23:30:02'),(8,'wedsz',0,1,'room-6a15e58999755','2026-05-26 23:55:00',60,'ended',NULL,'2026-05-26 18:25:13','2026-11-14 19:55:04','2026-05-26 23:55:15'),(9,'test1',1,1,'room-6af86e3ddcb55','2026-11-14 19:50:00',30,'ended',NULL,'2026-11-14 14:20:45','2026-11-14 19:52:41','2026-11-14 19:50:48'),(10,'tese2',0,1,'room-6af86f5385399','2026-11-14 19:55:00',30,'ended',NULL,'2026-11-14 14:25:23','2026-11-14 22:17:17','2026-11-14 19:55:25'),(11,'test3',0,1,'room-6af891147f8b3','2026-11-14 22:19:00',45,'ended',NULL,'2026-11-14 16:49:24','2026-11-14 22:20:01','2026-11-14 22:19:25'),(12,'test4',0,1,'room-6af897e571ee9','2026-11-14 22:48:00',60,'ended','uploads/recordings/test4_2026-11-14_17-18-35.webm','2026-11-14 17:18:29','2026-11-14 22:49:04','2026-11-14 22:48:34'),(13,'text5',0,1,'room-6af89e0dc9553','2026-11-14 23:14:00',30,'ended','uploads/recordings/text5_2026-11-14_17-44-54.webm','2026-11-14 17:44:45','2026-11-14 23:17:01','2026-11-14 23:14:47'),(14,'test6',0,1,'room-6af988e173bef','2026-11-15 15:56:00',30,'ended','uploads/recordings/test6_2026-11-15_10-26-52.webm','2026-11-15 10:26:41','2026-11-15 15:57:57','2026-11-15 15:56:46'),(15,'test7',0,1,'room-6af989a0b99b8','2026-11-15 15:59:00',45,'ended','uploads/recordings/test7_2026-11-15_10-29-55.webm','2026-11-15 10:29:52','2026-11-15 16:01:21','2026-11-15 15:59:54'),(16,'test8',0,1,'room-6af99e7e04b41','2026-11-15 17:28:00',60,'ended','uploads/recordings/test8_2026-11-15_11-58-56.webm','2026-11-15 11:58:54','2026-11-15 17:29:58','2026-11-15 17:28:55'),(17,'test9',0,1,'room-6af9b11149a11','2026-11-15 18:48:00',60,'ended',NULL,'2026-11-15 13:18:09','2026-11-15 18:49:05','2026-11-15 18:48:12'),(18,'test9',0,1,'room-6af9c15cc9a91','2026-11-15 19:57:00',60,'ended','uploads/recordings/test9_2026-11-15_14-27-43.webm','2026-11-15 14:27:40','2026-11-15 19:58:09','2026-11-15 19:57:42'),(19,'Live Doubt Clearing: Calculus & Algebra',3,2,'room_math_01','2026-12-03 17:00:00',60,'scheduled',NULL,'2026-12-02 18:12:37',NULL,NULL),(20,'Live Lab: Laws of Motion Simulation',4,3,'room_phys_01','2026-12-03 17:00:00',60,'scheduled',NULL,'2026-12-02 18:12:37',NULL,NULL),(21,'Python OOP Live Coding Session',6,5,'room_cs_01','2026-12-03 17:00:00',60,'scheduled',NULL,'2026-12-02 18:12:37',NULL,NULL);
/*!40000 ALTER TABLE `live_classes` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `live_doubt_replies`
--

DROP TABLE IF EXISTS `live_doubt_replies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `live_doubt_replies` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `doubt_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `reply` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `doubt_id` (`doubt_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `live_doubt_replies_ibfk_1` FOREIGN KEY (`doubt_id`) REFERENCES `live_doubts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `live_doubt_replies_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `live_doubt_replies`
--

LOCK TABLES `live_doubt_replies` WRITE;
/*!40000 ALTER TABLE `live_doubt_replies` DISABLE KEYS */;
/*!40000 ALTER TABLE `live_doubt_replies` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `live_doubts`
--

DROP TABLE IF EXISTS `live_doubts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `live_doubts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `question` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `class_id` (`class_id`),
  KEY `student_id` (`student_id`),
  CONSTRAINT `live_doubts_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `live_classes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `live_doubts_ibfk_2` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `live_doubts`
--

LOCK TABLES `live_doubts` WRITE;
/*!40000 ALTER TABLE `live_doubts` DISABLE KEYS */;
/*!40000 ALTER TABLE `live_doubts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `live_messages`
--

DROP TABLE IF EXISTS `live_messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `live_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `message` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `class_id` (`class_id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `live_messages_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `live_classes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `live_messages_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `live_messages`
--

LOCK TABLES `live_messages` WRITE;
/*!40000 ALTER TABLE `live_messages` DISABLE KEYS */;
INSERT INTO `live_messages` VALUES (1,1,3,'hi','2026-05-26 15:21:34'),(2,1,2,'aloe','2026-05-26 15:21:41'),(3,2,2,'ghy','2026-05-26 15:24:31'),(4,2,3,'hi','2026-05-26 15:25:19'),(5,8,3,'hi','2026-11-14 14:22:14'),(6,8,3,'hii','2026-11-14 14:24:16'),(7,8,2,'hii','2026-11-14 14:24:26');
/*!40000 ALTER TABLE `live_messages` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `messages`
--

DROP TABLE IF EXISTS `messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `sender_id` int(11) NOT NULL,
  `receiver_id` int(11) DEFAULT NULL,
  `batch_id` int(11) DEFAULT NULL,
  `message` text NOT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `sent_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `sender_id` (`sender_id`),
  KEY `receiver_id` (`receiver_id`),
  CONSTRAINT `messages_ibfk_1` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`),
  CONSTRAINT `messages_ibfk_2` FOREIGN KEY (`receiver_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `messages`
--

LOCK TABLES `messages` WRITE;
/*!40000 ALTER TABLE `messages` DISABLE KEYS */;
INSERT INTO `messages` VALUES (1,2,NULL,1,'hi',0,'2026-12-02 18:15:04'),(2,2,NULL,2,'hi',0,'2026-12-02 18:15:09');
/*!40000 ALTER TABLE `messages` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `notices`
--

DROP TABLE IF EXISTS `notices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notices` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(200) NOT NULL,
  `content` text DEFAULT NULL,
  `target_role` enum('all','student','teacher','admin') DEFAULT 'all',
  `batch_id` int(11) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `is_pinned` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_notices_batch` (`batch_id`),
  CONSTRAINT `fk_notices_batch` FOREIGN KEY (`batch_id`) REFERENCES `batches` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `notices`
--

LOCK TABLES `notices` WRITE;
/*!40000 ALTER TABLE `notices` DISABLE KEYS */;
INSERT INTO `notices` VALUES (1,'Welcome to EduSys!','Welcome to the AI-powered tuition system.','all',NULL,1,1,'2026-05-25 15:01:43'),(2,'Fee Reminder','Please pay fees before month end.','student',NULL,1,0,'2026-05-25 15:01:43'),(3,'test','test','all',NULL,1,0,'2026-05-25 15:56:05'),(4,'lhio','giyuy','',NULL,2,0,'2026-05-26 15:16:48'),(5,'rfg','fg','all',NULL,1,0,'2026-05-26 15:19:01');
/*!40000 ALTER TABLE `notices` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `notifications`
--

DROP TABLE IF EXISTS `notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `title` varchar(200) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `type` varchar(50) DEFAULT 'info',
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `notifications`
--

LOCK TABLES `notifications` WRITE;
/*!40000 ALTER TABLE `notifications` DISABLE KEYS */;
INSERT INTO `notifications` VALUES (1,3,'Enrollment Approved','Your request to join a batch has been approved by the teacher!','success',1,'2026-05-26 17:59:35'),(2,3,'Enrollment Approved','Your request to join a batch has been approved by the teacher!','success',1,'2026-12-02 18:19:52'),(8,3,'New Assignment: aaaaa','Due date: Dec 02, 2026','assignment',1,'2026-12-02 18:28:30'),(9,9,'New Assignment: Trigonometry Problem Set 1','Due date: Dec 07, 2026','assignment',0,'2026-12-02 18:28:42'),(10,11,'New Assignment: Trigonometry Problem Set 1','Due date: Dec 07, 2026','assignment',0,'2026-12-02 18:28:42'),(11,16,'New Assignment: Trigonometry Problem Set 1','Due date: Dec 07, 2026','assignment',0,'2026-12-02 18:28:42'),(12,3,'New Assignment: Trigonometry Problem Set 1','Due date: Dec 07, 2026','assignment',1,'2026-12-02 18:28:42'),(13,9,'New Assignment: Laws of Motion Lab Report','Due date: Dec 09, 2026','assignment',0,'2026-12-02 18:28:42'),(14,10,'New Assignment: Laws of Motion Lab Report','Due date: Dec 09, 2026','assignment',0,'2026-12-02 18:28:42'),(15,12,'New Assignment: Laws of Motion Lab Report','Due date: Dec 09, 2026','assignment',0,'2026-12-02 18:28:42'),(16,9,'New Assignment: Build a Python Calculator','Due date: Dec 06, 2026','assignment',0,'2026-12-02 18:28:42'),(17,12,'New Assignment: Build a Python Calculator','Due date: Dec 06, 2026','assignment',0,'2026-12-02 18:28:42'),(18,15,'New Assignment: Build a Python Calculator','Due date: Dec 06, 2026','assignment',0,'2026-12-02 18:28:42'),(19,3,'New Assignment: Build a Python Calculator','Due date: Dec 06, 2026','assignment',1,'2026-12-02 18:28:42'),(20,10,'New Assignment: Organic Nomenclature Quiz','Due date: Dec 08, 2026','assignment',0,'2026-12-02 18:28:42'),(21,13,'New Assignment: Organic Nomenclature Quiz','Due date: Dec 08, 2026','assignment',0,'2026-12-02 18:28:42'),(22,14,'New Assignment: Organic Nomenclature Quiz','Due date: Dec 08, 2026','assignment',0,'2026-12-02 18:28:42'),(24,2,'Assignment Submitted: aaaaa','Demo Student submitted this assignment.','assignment',0,'2026-12-02 18:28:47'),(25,3,'Assignment Graded: aaaaa','Marks: A+ — aaaaaaa','assignment',1,'2026-12-02 18:29:23'),(26,3,'Assignment Graded: aaaaa','Marks: 92.5 — Well solved!','assignment',0,'2026-12-02 18:31:45');
/*!40000 ALTER TABLE `notifications` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `packages`
--

DROP TABLE IF EXISTS `packages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `packages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `price` decimal(10,2) DEFAULT NULL,
  `duration_months` int(11) DEFAULT NULL,
  `type` enum('all_subjects','specific_subject','extracurricular') DEFAULT 'all_subjects',
  `teacher_id` int(11) DEFAULT NULL,
  `subject_ids` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `packages`
--

LOCK TABLES `packages` WRITE;
/*!40000 ALTER TABLE `packages` DISABLE KEYS */;
INSERT INTO `packages` VALUES (1,'Complete Science Bundle (PCM)','Includes Physics, Chemistry, and Mathematics live & recorded courses.',8999.00,6,'all_subjects',2,NULL,'2026-12-02 18:12:37'),(2,'Coding Bootcamp Track','Full Python & Web Development mastery with weekly projects.',4999.00,3,'specific_subject',5,NULL,'2026-12-02 18:12:37');
/*!40000 ALTER TABLE `packages` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `parent_students`
--

DROP TABLE IF EXISTS `parent_students`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `parent_students` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `parent_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `relationship` varchar(50) DEFAULT 'guardian',
  `is_primary` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_parent_student` (`parent_id`,`student_id`),
  KEY `idx_parent` (`parent_id`),
  KEY `idx_student` (`student_id`)
) ENGINE=InnoDB AUTO_INCREMENT=58 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `parent_students`
--

LOCK TABLES `parent_students` WRITE;
/*!40000 ALTER TABLE `parent_students` DISABLE KEYS */;
INSERT INTO `parent_students` VALUES (1,17,1,'guardian',1,'2026-12-04 03:36:18'),(2,18,2,'father',1,'2026-12-04 03:36:18'),(3,19,3,'father',1,'2026-12-04 03:36:18');
/*!40000 ALTER TABLE `parent_students` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `payout_requests`
--

DROP TABLE IF EXISTS `payout_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `payout_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_id` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `bank_details` text DEFAULT NULL,
  `status` enum('pending','approved','paid','rejected') DEFAULT 'pending',
  `admin_note` text DEFAULT NULL,
  `requested_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `teacher_id` (`teacher_id`),
  CONSTRAINT `payout_requests_ibfk_1` FOREIGN KEY (`teacher_id`) REFERENCES `teachers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `payout_requests`
--

LOCK TABLES `payout_requests` WRITE;
/*!40000 ALTER TABLE `payout_requests` DISABLE KEYS */;
/*!40000 ALTER TABLE `payout_requests` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `ptm_requests`
--

DROP TABLE IF EXISTS `ptm_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ptm_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `parent_id` int(11) NOT NULL,
  `teacher_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `requested_date` date NOT NULL,
  `requested_time` time DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('pending','approved','rejected','completed') DEFAULT 'pending',
  `teacher_remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ptm_parent` (`parent_id`),
  KEY `idx_ptm_teacher` (`teacher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `ptm_requests`
--

LOCK TABLES `ptm_requests` WRITE;
/*!40000 ALTER TABLE `ptm_requests` DISABLE KEYS */;
/*!40000 ALTER TABLE `ptm_requests` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `recordings`
--

DROP TABLE IF EXISTS `recordings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `recordings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` bigint(20) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `class_id` (`class_id`),
  CONSTRAINT `recordings_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `live_classes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `recordings`
--

LOCK TABLES `recordings` WRITE;
/*!40000 ALTER TABLE `recordings` DISABLE KEYS */;
INSERT INTO `recordings` VALUES (1,1,'uploads/recordings/class_1_1779808966.webm',5427,'2026-05-26 15:22:46'),(2,12,'uploads/recordings/test4_2026-11-14_17-18-35.webm',2509436,'2026-11-14 17:19:01'),(4,13,'uploads/recordings/text5_2026-11-14_17-44-54.webm',3559276,'2026-11-14 17:45:27'),(23,14,'uploads/recordings/test6_2026-11-15_10-26-52.webm',2042052,'2026-11-15 10:27:54'),(24,15,'uploads/recordings/test7_2026-11-15_10-29-55.webm',8434643,'2026-11-15 10:31:18'),(25,16,'uploads/recordings/test8_2026-11-15_11-58-56.webm',5445331,'2026-11-15 11:59:58'),(26,18,'uploads/recordings/test9_2026-11-15_14-27-43.webm',4439564,'2026-11-15 14:28:09');
/*!40000 ALTER TABLE `recordings` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `results`
--

DROP TABLE IF EXISTS `results`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `results` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `exam_id` int(11) NOT NULL,
  `marks_obtained` decimal(5,2) DEFAULT 0.00,
  `grade_letter` varchar(5) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `student_id` (`student_id`),
  KEY `exam_id` (`exam_id`),
  CONSTRAINT `results_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE,
  CONSTRAINT `results_ibfk_2` FOREIGN KEY (`exam_id`) REFERENCES `exams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `results`
--

LOCK TABLES `results` WRITE;
/*!40000 ALTER TABLE `results` DISABLE KEYS */;
INSERT INTO `results` VALUES (1,2,1,79.00,'B+',NULL,'2026-12-02 18:12:37'),(2,4,1,78.00,'B+',NULL,'2026-12-02 18:12:37'),(3,9,1,76.00,'B+',NULL,'2026-12-02 18:12:37'),(4,1,1,63.00,'B',NULL,'2026-12-02 18:12:37'),(5,2,2,70.00,'B+',NULL,'2026-12-02 18:12:37'),(6,3,2,96.00,'A+',NULL,'2026-12-02 18:12:37'),(7,5,2,74.00,'B+',NULL,'2026-12-02 18:12:37'),(8,1,4,0.00,'F',NULL,'2026-12-02 18:23:58');
/*!40000 ALTER TABLE `results` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `salary`
--

DROP TABLE IF EXISTS `salary`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `salary` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_id` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `month` varchar(20) DEFAULT NULL,
  `year` int(11) DEFAULT NULL,
  `paid_date` date DEFAULT NULL,
  `status` enum('paid','pending') DEFAULT 'pending',
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `teacher_id` (`teacher_id`),
  CONSTRAINT `salary_ibfk_1` FOREIGN KEY (`teacher_id`) REFERENCES `teachers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `salary`
--

LOCK TABLES `salary` WRITE;
/*!40000 ALTER TABLE `salary` DISABLE KEYS */;
/*!40000 ALTER TABLE `salary` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `salary_requests`
--

DROP TABLE IF EXISTS `salary_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `salary_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_id` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `admin_remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `teacher_id` (`teacher_id`),
  CONSTRAINT `salary_requests_ibfk_1` FOREIGN KEY (`teacher_id`) REFERENCES `teachers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `salary_requests`
--

LOCK TABLES `salary_requests` WRITE;
/*!40000 ALTER TABLE `salary_requests` DISABLE KEYS */;
/*!40000 ALTER TABLE `salary_requests` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `schedules`
--

DROP TABLE IF EXISTS `schedules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `schedules` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_id` int(11) NOT NULL,
  `batch_id` int(11) DEFAULT NULL,
  `title` varchar(200) DEFAULT NULL,
  `day_of_week` enum('Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday') DEFAULT NULL,
  `start_time` time DEFAULT NULL,
  `end_time` time DEFAULT NULL,
  `location` varchar(200) DEFAULT 'Online',
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `teacher_id` (`teacher_id`),
  KEY `batch_id` (`batch_id`),
  CONSTRAINT `schedules_ibfk_1` FOREIGN KEY (`teacher_id`) REFERENCES `teachers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `schedules_ibfk_2` FOREIGN KEY (`batch_id`) REFERENCES `batches` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `schedules`
--

LOCK TABLES `schedules` WRITE;
/*!40000 ALTER TABLE `schedules` DISABLE KEYS */;
INSERT INTO `schedules` VALUES (2,2,3,'Algebra & Trigonometry Pro Lecture','Monday','15:00:00','16:00:00','Online Live Room',NULL,'2026-12-02 18:12:37'),(3,3,4,'Physics Mechanics & Optics Lecture','Tuesday','16:00:00','17:00:00','Online Live Room',NULL,'2026-12-02 18:12:37'),(4,4,5,'Organic & Physical Chemistry Lecture','Wednesday','17:00:00','18:00:00','Online Live Room',NULL,'2026-12-02 18:12:37'),(5,5,6,'Python & Web Development Lecture','Thursday','18:00:00','19:00:00','Online Live Room',NULL,'2026-12-02 18:12:37'),(6,6,7,'English Grammar & Literature Lecture','Friday','15:00:00','16:00:00','Online Live Room',NULL,'2026-12-02 18:12:37'),(7,4,8,'Biology & Genetics Lab Lecture','Saturday','16:00:00','17:00:00','Online Live Room',NULL,'2026-12-02 18:12:37'),(8,6,9,'Modern World History Lecture','Monday','17:00:00','18:00:00','Online Live Room',NULL,'2026-12-02 18:12:37'),(9,6,10,'Microeconomics & Finance Lecture','Tuesday','18:00:00','19:00:00','Online Live Room',NULL,'2026-12-02 18:12:37');
/*!40000 ALTER TABLE `schedules` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `students`
--

DROP TABLE IF EXISTS `students`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `students` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `roll_number` varchar(50) DEFAULT NULL,
  `date_of_birth` date DEFAULT NULL,
  `gender` enum('male','female','other') DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `parent_name` varchar(150) DEFAULT NULL,
  `parent_phone` varchar(20) DEFAULT NULL,
  `grade` varchar(20) DEFAULT NULL,
  `admission_date` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `roll_number` (`roll_number`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `students_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `students`
--

LOCK TABLES `students` WRITE;
/*!40000 ALTER TABLE `students` DISABLE KEYS */;
INSERT INTO `students` VALUES (1,3,'STU0001',NULL,NULL,'9876543211',NULL,'Demo Parent',NULL,'Grade 10','2026-05-25'),(2,9,'STU0009',NULL,'male','9811102001',NULL,'Rajesh Kumar',NULL,'10','2026-07-14'),(3,10,'STU0010',NULL,'female','9811102002',NULL,'Suresh Patel',NULL,'12','2026-06-12'),(4,11,'STU0011',NULL,'male','9811102003',NULL,'Joseph Mathew',NULL,'10','2026-07-28'),(5,12,'STU0012',NULL,'female','9811102004',NULL,'Krishnan Iyer',NULL,'11','2026-10-19'),(6,13,'STU0013',NULL,'male','9811102005',NULL,'Amitabh Roy',NULL,'12','2026-06-14'),(7,14,'STU0014',NULL,'female','9811102006',NULL,'Zafar Ali',NULL,'11','2026-07-16'),(8,15,'STU0015',NULL,'male','9811102007',NULL,'Prakash Das',NULL,'10','2026-06-26'),(9,16,'STU0016',NULL,'female','9811102008',NULL,'George Varghese',NULL,'12','2026-08-05');
/*!40000 ALTER TABLE `students` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `study_materials`
--

DROP TABLE IF EXISTS `study_materials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `study_materials` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `subject_id` int(11) DEFAULT NULL,
  `uploaded_by` int(11) DEFAULT NULL,
  `type` enum('pdf','video','image','link') DEFAULT 'pdf',
  `download_count` int(11) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `study_materials`
--

LOCK TABLES `study_materials` WRITE;
/*!40000 ALTER TABLE `study_materials` DISABLE KEYS */;
INSERT INTO `study_materials` VALUES (1,'Quadratic Equations & Algebra Notes','Complete formula sheet and solved examples.','mat_69d0d7f634274.pdf',1,4,'pdf',12,'2026-12-02 18:12:37'),(2,'Newtons Laws & Kinematics Guide','Core mechanics problems with step-by-step solutions.','mat_6b10380723b53.pdf',2,5,'pdf',12,'2026-12-02 18:12:37'),(3,'Periodic Table & Chemical Bonding','Detailed organic and inorganic reaction summary.','mat_69d0d7f634274.pdf',3,6,'pdf',12,'2026-12-02 18:12:37'),(4,'Python Functions & Data Structures','Hands-on coding exercises for beginners.','mat_6b10380723b53.pdf',5,7,'pdf',12,'2026-12-02 18:12:37'),(5,'Essay Writing & Grammar Workbook','Practice worksheets for tenses and comprehension.','mat_69d0d7f634274.pdf',4,8,'pdf',12,'2026-12-02 18:12:37'),(6,'Cell Biology & Genetics Diagrams','High-yield diagrams for exam revision.','mat_6b10380723b53.pdf',6,6,'pdf',12,'2026-12-02 18:12:37'),(7,'test','est','mat_6b1061d069aa8.pdf',1,2,'pdf',2,'2026-12-02 18:22:08');
/*!40000 ALTER TABLE `study_materials` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `subjects`
--

DROP TABLE IF EXISTS `subjects`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `subjects` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `code` varchar(20) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `subjects`
--

LOCK TABLES `subjects` WRITE;
/*!40000 ALTER TABLE `subjects` DISABLE KEYS */;
INSERT INTO `subjects` VALUES (1,'Mathematics','MATH101',NULL,'2026-05-25 15:01:42'),(2,'Physics','PHY101',NULL,'2026-05-25 15:01:42'),(3,'Chemistry','CHEM101',NULL,'2026-05-25 15:01:42'),(4,'English','ENG101',NULL,'2026-05-25 15:01:42'),(5,'Computer Science','CS101',NULL,'2026-05-25 15:01:42'),(6,'Biology','BIO101',NULL,'2026-05-25 15:01:42'),(7,'History','HIST101',NULL,'2026-05-25 15:01:42'),(8,'Economics','ECO101',NULL,'2026-05-25 15:01:42');
/*!40000 ALTER TABLE `subjects` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `submissions`
--

DROP TABLE IF EXISTS `submissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `submissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `assignment_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `marks` decimal(5,2) DEFAULT NULL,
  `feedback` text DEFAULT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `status` enum('submitted','graded','late') DEFAULT 'submitted',
  PRIMARY KEY (`id`),
  KEY `assignment_id` (`assignment_id`),
  KEY `student_id` (`student_id`),
  CONSTRAINT `submissions_ibfk_1` FOREIGN KEY (`assignment_id`) REFERENCES `assignments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `submissions_ibfk_2` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `submissions`
--

LOCK TABLES `submissions` WRITE;
/*!40000 ALTER TABLE `submissions` DISABLE KEYS */;
INSERT INTO `submissions` VALUES (1,3,1,'sub_1_3_1796236091.pdf','aaaaaaaaaa',NULL,NULL,'2026-12-02 18:28:11','submitted'),(2,5,1,'sub_1_5_1796236127.pdf','aaaaaaaa',92.50,'Well solved!','2026-12-02 18:28:47','graded');
/*!40000 ALTER TABLE `submissions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `teacher_attendance`
--

DROP TABLE IF EXISTS `teacher_attendance`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `teacher_attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `status` enum('present','absent','late') DEFAULT 'present',
  `marked_by` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_teacher_date` (`teacher_id`,`date`),
  KEY `marked_by` (`marked_by`),
  CONSTRAINT `teacher_attendance_ibfk_1` FOREIGN KEY (`teacher_id`) REFERENCES `teachers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `teacher_attendance_ibfk_2` FOREIGN KEY (`marked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `teacher_attendance`
--

LOCK TABLES `teacher_attendance` WRITE;
/*!40000 ALTER TABLE `teacher_attendance` DISABLE KEYS */;
/*!40000 ALTER TABLE `teacher_attendance` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `teachers`
--

DROP TABLE IF EXISTS `teachers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `teachers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `qualification` varchar(255) DEFAULT NULL,
  `specialization` varchar(255) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `gender` enum('male','female','other') DEFAULT NULL,
  `experience_years` int(11) DEFAULT 0,
  `salary` decimal(10,2) DEFAULT 0.00,
  `document_path` varchar(255) DEFAULT NULL,
  `approval_status` enum('pending','approved','rejected') DEFAULT 'approved',
  `joined_date` date DEFAULT NULL,
  `rating` decimal(3,2) DEFAULT 0.00,
  `verification_status` enum('pending_submission','submitted','verified','rejected') DEFAULT 'pending_submission',
  `aadhar_number` varchar(20) DEFAULT NULL,
  `aadhar_file` varchar(255) DEFAULT NULL,
  `certificate_file` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `teachers_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `teachers`
--

LOCK TABLES `teachers` WRITE;
/*!40000 ALTER TABLE `teachers` DISABLE KEYS */;
INSERT INTO `teachers` VALUES (1,2,'M.Sc Mathematics','Mathematics, Physics','9876543210','iyygyi',NULL,5,35000.00,NULL,'approved',NULL,0.00,'verified','tdrtr','aadhar_2_1779808536.png','cert_2_1779808536.png'),(2,4,'M.Sc Mathematics','Mathematics, Calculus','9876501001',NULL,'male',7,45000.00,NULL,'approved','2025-12-30',4.80,'verified',NULL,NULL,NULL),(3,5,'M.Sc Physics','Physics, Mechanics','9876501002',NULL,'female',6,42000.00,NULL,'approved','2026-05-13',4.80,'verified',NULL,NULL,NULL),(4,6,'Ph.D Chemistry','Chemistry, Biology','9876501003',NULL,'female',9,52000.00,NULL,'approved','2026-01-14',4.80,'verified',NULL,NULL,NULL),(5,7,'M.Tech CS','Computer Science, Python','9876501004',NULL,'male',5,48000.00,NULL,'approved','2026-02-13',4.80,'verified',NULL,NULL,NULL),(6,8,'M.A. English','English, Economics, History','9876501005',NULL,'female',8,40000.00,NULL,'approved','2026-02-02',4.80,'verified',NULL,NULL,NULL);
/*!40000 ALTER TABLE `teachers` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `test_attempts`
--

DROP TABLE IF EXISTS `test_attempts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `test_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `exam_id` int(11) NOT NULL,
  `answers` text DEFAULT NULL,
  `score` decimal(5,2) DEFAULT 0.00,
  `total_questions` int(11) DEFAULT 0,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `student_id` (`student_id`),
  KEY `exam_id` (`exam_id`),
  CONSTRAINT `test_attempts_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE CASCADE,
  CONSTRAINT `test_attempts_ibfk_2` FOREIGN KEY (`exam_id`) REFERENCES `exams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `test_attempts`
--

LOCK TABLES `test_attempts` WRITE;
/*!40000 ALTER TABLE `test_attempts` DISABLE KEYS */;
INSERT INTO `test_attempts` VALUES (1,1,4,'{\"7\":\"safsdfsdf\"}',0.00,5,'2026-12-02 18:23:58');
/*!40000 ALTER TABLE `test_attempts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `test_questions`
--

DROP TABLE IF EXISTS `test_questions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `test_questions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `exam_id` int(11) NOT NULL,
  `type` enum('mcq','text') NOT NULL DEFAULT 'mcq',
  `question` text NOT NULL,
  `option_a` varchar(300) DEFAULT NULL,
  `option_b` varchar(300) DEFAULT NULL,
  `option_c` varchar(300) DEFAULT NULL,
  `option_d` varchar(300) DEFAULT NULL,
  `correct_answer` enum('a','b','c','d') DEFAULT NULL,
  `marks` int(11) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `exam_id` (`exam_id`),
  CONSTRAINT `test_questions_ibfk_1` FOREIGN KEY (`exam_id`) REFERENCES `exams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `test_questions`
--

LOCK TABLES `test_questions` WRITE;
/*!40000 ALTER TABLE `test_questions` DISABLE KEYS */;
INSERT INTO `test_questions` VALUES (1,1,'mcq','Sample Question 1 for Mathematics Mid-Term Exam: What is the standard unit or base value?','Option A','Option B','Option C','Option D','a',10,'2026-12-02 18:12:37'),(2,1,'mcq','Sample Question 2 for Mathematics Mid-Term Exam: Select the correct statement.','First Choice','Second Choice','Third Choice','Fourth Choice','b',10,'2026-12-02 18:12:37'),(3,2,'mcq','Sample Question 1 for Physics Mechanics Unit Test: What is the standard unit or base value?','Option A','Option B','Option C','Option D','a',10,'2026-12-02 18:12:37'),(4,2,'mcq','Sample Question 2 for Physics Mechanics Unit Test: Select the correct statement.','First Choice','Second Choice','Third Choice','Fourth Choice','b',10,'2026-12-02 18:12:37'),(5,3,'mcq','Sample Question 1 for Python Basics Assessment: What is the standard unit or base value?','Option A','Option B','Option C','Option D','a',10,'2026-12-02 18:12:37'),(6,3,'mcq','Sample Question 2 for Python Basics Assessment: Select the correct statement.','First Choice','Second Choice','Third Choice','Fourth Choice','b',10,'2026-12-02 18:12:37'),(7,4,'text','sfdgsfdg',NULL,NULL,NULL,NULL,NULL,5,'2026-12-02 18:18:40');
/*!40000 ALTER TABLE `test_questions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `transactions`
--

DROP TABLE IF EXISTS `transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `transactions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `type` enum('fee_payment','salary','refund','other') DEFAULT 'fee_payment',
  `description` varchar(255) DEFAULT NULL,
  `reference_id` int(11) DEFAULT NULL,
  `status` enum('success','pending','failed') DEFAULT 'success',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `transactions_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `transactions`
--

LOCK TABLES `transactions` WRITE;
/*!40000 ALTER TABLE `transactions` DISABLE KEYS */;
/*!40000 ALTER TABLE `transactions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','teacher','student','parent') NOT NULL DEFAULT 'student',
  `avatar` varchar(255) DEFAULT NULL,
  `status` enum('active','inactive','pending') DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES (1,'System Admin','admin@edusys.com','$2y$10$7Wx5CP3pi9kXSTmJ7i.is.Pl/eANRxEQ/jCa3zHfTScbIjNsJL8VK','admin',NULL,'active','2026-05-25 15:01:43','2026-05-25 16:51:45'),(2,'Demo Teacher','teacher@edusys.com','$2y$10$7Wx5CP3pi9kXSTmJ7i.is.Pl/eANRxEQ/jCa3zHfTScbIjNsJL8VK','teacher',NULL,'active','2026-05-25 15:01:43','2026-05-25 15:01:43'),(3,'Demo Student','student@edusys.com','$2y$10$7Wx5CP3pi9kXSTmJ7i.is.Pl/eANRxEQ/jCa3zHfTScbIjNsJL8VK','student',NULL,'active','2026-05-25 15:01:43','2026-05-25 15:01:43'),(4,'Arjun Menon','a@teacher.com','$2y$10$ixpv4QRR2QDUIRmZQBvmdukfx0OWlswhcMykUEapmxRDMyshMrF/W','teacher',NULL,'active','2026-12-02 18:12:36','2026-12-02 18:12:36'),(5,'Bhavna Nair','b@teacher.com','$2y$10$YQ6r/DF4cYpOnHSjR2grYu8wvuye2iaJu8xTWfS73feTl9fVIqxji','teacher',NULL,'active','2026-12-02 18:12:36','2026-12-02 18:12:36'),(6,'Chitra Verma','c@teacher.com','$2y$10$N/WFhgHJl..kFVQC/FzHBe6gqGvf1aAlCTRnwgFxNyBYtPQpoodHG','teacher',NULL,'active','2026-12-02 18:12:36','2026-12-02 18:12:36'),(7,'Deepak Sharma','d@teacher.com','$2y$10$Ky1LRzY2oVDw2WpaeDwLKOWrn8dUtdVIcJrysdhfW21riPCz1jyGm','teacher',NULL,'active','2026-12-02 18:12:36','2026-12-02 18:12:36'),(8,'Elena Thomas','e@teacher.com','$2y$10$nnKssFMDY0Xb.R2EZ1LngedARat1KDKpgiKCWwniy3NJmKLFIXVBS','teacher',NULL,'active','2026-12-02 18:12:36','2026-12-02 18:12:36'),(9,'Aarav Kumar','a@student.com','$2y$10$oOfSaQMOpM0F74rZ.Yfq8eyP75iEBm9IN/n0Tw6D4oOeCcV4TR.O.','student',NULL,'active','2026-12-02 18:12:36','2026-12-02 18:12:36'),(10,'Bina Patel','b@student.com','$2y$10$K4cMHh7b94KxgYL5N9ZNwe2vZVJmMJaWlf4vX8YSX2bNWbZETKnUS','student',NULL,'active','2026-12-02 18:12:36','2026-12-02 18:12:36'),(11,'Caleb Joseph','c@student.com','$2y$10$Bmc2oo5lKn9eooWiXpHNLOzaJG2SN4fZ2Q4Ro23yYA20QGGKIQtgW','student',NULL,'active','2026-12-02 18:12:36','2026-12-02 18:12:36'),(12,'Divya Krishnan','d@student.com','$2y$10$U791tomteX6SQT8y1u9JFuqcrs5rAORa3MUtTvLeeqGdrlkBfwymC','student',NULL,'active','2026-12-02 18:12:36','2026-12-02 18:12:36'),(13,'Eshan Roy','e@student.com','$2y$10$q2AZ..1YZ864ZE/nTqOR/e7NC8eUR7M8.5oiSzBTn180Wl1rpypqO','student',NULL,'active','2026-12-02 18:12:37','2026-12-02 18:12:37'),(14,'Fatima Ali','f@student.com','$2y$10$OgR.1FJ95tUiwwbD14D1ge7WJhhei/6RRVDECGb8wB0kH2wWLQC12','student',NULL,'active','2026-12-02 18:12:37','2026-12-02 18:12:37'),(15,'Gautam Das','g@student.com','$2y$10$WoGjPdxCmhsMKma/ndBzp..ePuLKAQHU88pI1LVe.xqDUkttzOXca','student',NULL,'active','2026-12-02 18:12:37','2026-12-02 18:12:37'),(16,'Hana George','h@student.com','$2y$10$kEScGd3qjQ6Lku0WxU3kbODPNtGX6StuwQklCK0AZaNgbUyCI2uxC','student',NULL,'active','2026-12-02 18:12:37','2026-12-02 18:12:37'),(17,'Demo Parent','parent@edusys.com','$2y$10$St9iozV3pJtm3hyJuFwUI.kSsBUgRnYuFukEZIp.0LfuSSa1EXhK6','parent',NULL,'active','2026-12-04 03:36:18','2026-12-04 03:36:18'),(18,'Rajesh Kumar','a@parent.com','$2y$10$yjEMHqit/hLnGWJKAlHCy.saUG7.8ydXuwSro5QK7/SpLi7g.b1WW','parent',NULL,'active','2026-12-04 03:36:18','2026-12-04 03:36:18'),(19,'Suresh Patel','b@parent.com','$2y$10$Gmeql/wGBOmOzSVnxhtlgOFu0f4aOyRQtj36erdsE6nImL1.qXJbe','parent',NULL,'active','2026-12-04 03:36:18','2026-12-04 03:36:18');
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `webrtc_peers`
--

DROP TABLE IF EXISTS `webrtc_peers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `webrtc_peers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `user_name` varchar(150) DEFAULT NULL,
  `user_role` varchar(20) DEFAULT NULL,
  `last_ping` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_peer` (`class_id`,`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6038 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `webrtc_peers`
--

LOCK TABLES `webrtc_peers` WRITE;
/*!40000 ALTER TABLE `webrtc_peers` DISABLE KEYS */;
/*!40000 ALTER TABLE `webrtc_peers` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `webrtc_signals`
--

DROP TABLE IF EXISTS `webrtc_signals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `webrtc_signals` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `from_user` int(11) NOT NULL,
  `to_user` int(11) NOT NULL,
  `signal_type` varchar(20) NOT NULL,
  `signal_data` longtext NOT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=768 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `webrtc_signals`
--

LOCK TABLES `webrtc_signals` WRITE;
/*!40000 ALTER TABLE `webrtc_signals` DISABLE KEYS */;
/*!40000 ALTER TABLE `webrtc_signals` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Dumping routines for database 'tuition_system'
--
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-04  9:07:17
