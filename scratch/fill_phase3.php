<?php

$dir = __DIR__ . '/../database/migrations/';
$files = scandir($dir);

$migrations = [
    'student_profiles' => '
            $table->id();
            $table->foreignId("user_id")->constrained()->onDelete("cascade");
            $table->string("admission_number", 50)->unique();
            $table->string("first_name", 100);
            $table->string("last_name", 100);
            $table->string("other_names", 100)->nullable();
            $table->date("date_of_birth")->nullable();
            $table->string("gender", 20)->nullable();
            $table->string("national_id", 50)->nullable();
            $table->string("phone", 50)->nullable();
            $table->string("alternative_phone", 50)->nullable();
            $table->text("address")->nullable();
            $table->foreignId("program_id")->nullable()->constrained("programs")->onDelete("set null");
            $table->foreignId("intake_id")->nullable()->constrained("intakes")->onDelete("set null");
            $table->string("status", 30)->default("active");
            $table->timestamps();
            $table->softDeletes();
    ',
    'student_guardians' => '
            $table->id();
            $table->foreignId("student_profile_id")->constrained("student_profiles")->onDelete("cascade");
            $table->string("full_name", 150);
            $table->string("relationship", 50);
            $table->string("phone", 50);
            $table->string("alternative_phone", 50)->nullable();
            $table->string("email", 150)->nullable();
            $table->text("address")->nullable();
            $table->boolean("is_primary")->default(false);
            $table->boolean("is_emergency_contact")->default(false);
            $table->timestamps();
    ',
    'student_status_histories' => '
            $table->id();
            $table->foreignId("student_profile_id")->constrained("student_profiles")->onDelete("cascade");
            $table->string("old_status", 30)->nullable();
            $table->string("new_status", 30);
            $table->text("reason")->nullable();
            $table->foreignId("changed_by")->nullable()->constrained("users")->onDelete("set null");
            $table->timestamps();
    ',
    'student_documents' => '
            $table->id();
            $table->foreignId("student_profile_id")->constrained("student_profiles")->onDelete("cascade");
            $table->string("document_type", 100);
            $table->string("file_path", 500);
            $table->string("original_name", 255);
            $table->foreignId("uploaded_by")->nullable()->constrained("users")->onDelete("set null");
            $table->timestamps();
    ',
    'teacher_profiles' => '
            $table->id();
            $table->foreignId("user_id")->constrained()->onDelete("cascade");
            $table->string("employee_number", 50)->unique();
            $table->string("first_name", 100);
            $table->string("last_name", 100);
            $table->string("other_names", 100)->nullable();
            $table->date("date_of_birth")->nullable();
            $table->string("gender", 20)->nullable();
            $table->string("national_id", 50)->nullable();
            $table->string("phone", 50)->nullable();
            $table->text("address")->nullable();
            $table->json("qualifications")->nullable();
            $table->date("hire_date")->nullable();
            $table->string("status", 30)->default("active");
            $table->timestamps();
            $table->softDeletes();
    ',
    'department_teacher' => '
            $table->foreignId("department_id")->constrained("departments")->onDelete("cascade");
            $table->foreignId("teacher_id")->constrained("teacher_profiles")->onDelete("cascade");
            $table->primary(["department_id", "teacher_id"]);
            $table->timestamps();
    '
];

foreach ($files as $file) {
    foreach ($migrations as $key => $schema) {
        if (strpos($file, $key) !== false) {
            $content = file_get_contents($dir . $file);
            $content = preg_replace('/Schema::create.*?function \(Blueprint \$table\) \{(.*?)\}/s', "Schema::create('$key', function (Blueprint \$table) {\n$schema\n        })", $content);
            file_put_contents($dir . $file, $content);
            echo "Updated $file\n";
        }
    }
}
