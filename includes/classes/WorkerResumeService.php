<?php
declare(strict_types=1);

/**
 * FixItPro — Worker Structured Resume & Skills Profile Service
 *
 * Implements Step 7 of Phase 3 Service-Based Worker Eligibility.
 * Manages structured profile persistence, validation, and strict PII access control.
 *
 * PRIVACY INVARIANTS:
 * - PDF Resumes and Employment Reference phone numbers are confidential under RA 10173.
 * - Access is EXCLUSIVELY granted to the owning worker and authorized administrators.
 * - Customers receive a sanitized public profile view only.
 * - Beginners (0 years experience) are fully supported.
 * - Self-declared skills, experience, and tools are NEVER marked or displayed as verified.
 */
class WorkerResumeService {

    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * Validate and save the worker's structured skills profile.
     *
     * @param int $workerProfileId
     * @param array $data Input data array
     * @return array ['success' => bool, 'errors' => array]
     */
    public function saveStructuredProfile(int $workerProfileId, array $data): array {
        $errors = [];

        // 1. Professional Introduction (Mandatory, max 2000 chars)
        $bio = trim((string)($data['bio'] ?? ''));
        if ($bio === '') {
            $errors['bio'] = 'Professional introduction (bio) is required.';
        } elseif (mb_strlen($bio) > 2000) {
            $errors['bio'] = 'Professional introduction must not exceed 2000 characters.';
        }

        // 2. Experience Years (Mandatory, 0 to 50 permitted — beginners allowed 0)
        if (!isset($data['experience_years']) || !is_numeric($data['experience_years'])) {
            $errors['experience_years'] = 'Years of experience is required (0 allowed for beginners).';
        } else {
            $experienceYears = (int)$data['experience_years'];
            if ($experienceYears < 0 || $experienceYears > 50) {
                $errors['experience_years'] = 'Experience must be between 0 and 50 years.';
            }
        }

        // 3. Optional Education Level & Institution
        $educationLevel = !empty($data['education_level']) ? trim((string)$data['education_level']) : null;
        $educationInstitution = !empty($data['education_institution']) ? trim((string)$data['education_institution']) : null;

        // 4. Optional Work History JSON (Array of {job_title, employer, period, description})
        $workHistoryJson = null;
        if (!empty($data['work_history'])) {
            if (is_array($data['work_history'])) {
                $workHistoryJson = json_encode($data['work_history'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } elseif (is_string($data['work_history'])) {
                $decoded = json_decode($data['work_history'], true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $workHistoryJson = $data['work_history'];
                } else {
                    $errors['work_history'] = 'Work history must be valid JSON or structured array.';
                }
            }
        }

        // 5. Optional Employment References JSON (Array of {name, relation, phone}) - PRIVATE
        $referencesJson = null;
        if (!empty($data['references'])) {
            if (is_array($data['references'])) {
                $referencesJson = json_encode($data['references'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } elseif (is_string($data['references'])) {
                $decoded = json_decode($data['references'], true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $referencesJson = $data['references'];
                } else {
                    $errors['references'] = 'References must be valid JSON or structured array.';
                }
            }
        }

        // 6. Tools Declared JSON (Aggregate tool checklist)
        $toolsDeclaredJson = null;
        if (!empty($data['tools_declared'])) {
            if (is_array($data['tools_declared'])) {
                $toolsDeclaredJson = json_encode($data['tools_declared'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } elseif (is_string($data['tools_declared'])) {
                $toolsDeclaredJson = $data['tools_declared'];
            }
        }

        // 7. Safety Pledge Acknowledged
        $safetyPledgeAgreed = !empty($data['agree_safety_pledge']);

        // 8. Optional PDF Resume File Path (Validated server-side upload path)
        $resumeFilePath = !empty($data['resume_file_path']) ? trim((string)$data['resume_file_path']) : null;

        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors];
        }

        // Execute Profile Update
        $now = date('Y-m-d H:i:s');
        $safetyPledgeTimestamp = $safetyPledgeAgreed ? $now : null;
        $resumeCompletedTimestamp = (!empty($bio) && isset($experienceYears)) ? $now : null;

        $stmt = $this->pdo->prepare(
            'UPDATE worker_profiles SET
                bio = :bio,
                experience_years = :experience_years,
                education_level = :education_level,
                education_institution = :education_institution,
                resume_file_path = COALESCE(:resume_file_path, resume_file_path),
                work_history_json = :work_history_json,
                references_json = :references_json,
                tools_declared_json = :tools_declared_json,
                safety_pledge_agreed_at = COALESCE(:safety_pledge_agreed_at, safety_pledge_agreed_at),
                resume_completed_at = COALESCE(:resume_completed_at, resume_completed_at)
             WHERE id = :profile_id'
        );

        $stmt->execute([
            ':bio' => $bio,
            ':experience_years' => $experienceYears,
            ':education_level' => $educationLevel,
            ':education_institution' => $educationInstitution,
            ':resume_file_path' => $resumeFilePath,
            ':work_history_json' => $workHistoryJson,
            ':references_json' => $referencesJson,
            ':tools_declared_json' => $toolsDeclaredJson,
            ':safety_pledge_agreed_at' => $safetyPledgeTimestamp,
            ':resume_completed_at' => $resumeCompletedTimestamp,
            ':profile_id' => $workerProfileId,
        ]);

        return ['success' => true, 'errors' => []];
    }

    /**
     * Check if a user session is authorized to view or download a private worker resume PDF.
     * Only the owning worker and platform administrators are authorized.
     */
    public function canAccessPrivateResume(?array $sessionUser, int $workerProfileId): bool {
        if (!$sessionUser || empty($sessionUser['id'])) {
            return false;
        }

        // Administrators are authorized
        if (($sessionUser['role'] ?? '') === 'admin') {
            return true;
        }

        // Check if session user owns this worker profile
        $stmt = $this->pdo->prepare('SELECT user_id FROM worker_profiles WHERE id = ?');
        $stmt->execute([$workerProfileId]);
        $ownerUserId = (int)$stmt->fetchColumn();

        return $ownerUserId > 0 && $ownerUserId === (int)$sessionUser['id'];
    }

    /**
     * Sanitize a worker profile for public customer view.
     * Strips confidential references, private resume file paths, and unverified flags.
     */
    public function sanitizeProfileForPublic(array $profile): array {
        return [
            'id' => (int)($profile['id'] ?? 0),
            'user_id' => (int)($profile['user_id'] ?? 0),
            'bio' => htmlspecialchars((string)($profile['bio'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'experience_years' => (int)($profile['experience_years'] ?? 0),
            'education_level' => htmlspecialchars((string)($profile['education_level'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'education_institution' => htmlspecialchars((string)($profile['education_institution'] ?? ''), ENT_QUOTES, 'UTF-8'),
            'tools_declared' => $profile['tools_declared_json'] ?? null,
            'work_history' => $profile['work_history_json'] ?? null,
            'safety_pledge_agreed' => !empty($profile['safety_pledge_agreed_at']),
            'is_self_declared' => true, // Explicit indication: self-declared claims are NOT verified credentials
            // Confidential fields explicitly removed:
            // 'references_json' => STRIPPED
            // 'resume_file_path' => STRIPPED
        ];
    }
}

