@echo off
REM ============================================
REM Cemetery System - SMS Reminder Batch File
REM ============================================
REM 
REM This batch file runs the SMS reminder script
REM Set up via Windows Task Scheduler to run daily
REM
REM Instructions:
REM 1. Open Task Scheduler (taskschd.msc)
REM 2. Create Basic Task
REM 3. Set trigger: Daily at 8:00 AM
REM 4. Set action: Start a program
REM 5. Browse to this batch file
REM 6. Complete the wizard
REM
REM ============================================

REM Set the path to XAMPP PHP
set PHP_PATH=C:\xampp\php

REM Set the path to the cemetery system
set SYSTEM_PATH=C:\xampp\htdocs\cemetery_system

REM Change to system directory
cd /d "%SYSTEM_PATH%"

REM Run the SMS reminder script
"%PHP_PATH%\php.exe" -f "%SYSTEM_PATH%\api\send_reminders.php"

REM Exit
exit

