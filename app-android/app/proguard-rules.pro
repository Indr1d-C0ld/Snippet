# il lavoro in secondo piano viene creato per nome da WorkManager
-keep class * extends androidx.work.ListenableWorker { <init>(...); }
