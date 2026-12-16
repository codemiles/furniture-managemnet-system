<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('erp:backup-local')->dailyAt('02:00')->timezone('Asia/Dhaka');
