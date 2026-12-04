<?php
require_once __DIR__.'/../helpers/PersonnelFormatting.php';
/**
 * Applicant Model
 * Manages applicants and applications using the frozen schema.
 */

class Applicant {
    private PDO $db;

    public function __construct(PDO $databaseConnection) {
        $this->db = $databaseConnection;
    }

    public function getAll(array $filters = []): array {
        $sql = "SELECT a.*,
                       TRIM(CONCAT(IFNULL(CONCAT(a.title, ' '), ''), a.first_name, ' ', IFNULL(CONCAT(a.middle_name, ' '), ''), a.last_name, IFNULL(CONCAT(' ', a.suffix), ''))) AS full_name,
                       u.username AS created_by_name,
                       (SELECT COUNT(*) FROM applications WHERE applicant_id = a.id) AS total_applications,
                       (SELECT status FROM applications WHERE applicant_id = a.id ORDER BY applied_at DESC,id DESC LIMIT 1) AS latest_status
                FROM applicants a
                LEFT JOIN users u ON a.created_by = u.id
                WHERE 1=1";

        $params = [];

        if (!empty($filters['search'])) {
            // MySQL native prepared statements do not allow the same named
            // placeholder to be reused multiple times in one statement.
            $sql .= " AND (a.first_name LIKE :search_first
                        OR a.last_name LIKE :search_last
                        OR a.former_name LIKE :search_former
                        OR a.email LIKE :search_email)";
            $search = '%' . $filters['search'] . '%';
            $params['search_first'] = $search;
            $params['search_last'] = $search;
            $params['search_former'] = $search;
            $params['search_email'] = $search;
        }

        if (!empty($filters['department_id'])) {
            $sql .= " AND a.id IN (
                SELECT app.applicant_id
                FROM applications app
                JOIN positions p ON app.position_id = p.id
                WHERE p.department_id = :dept_id
            )";
            $params['dept_id'] = (int)$filters['department_id'];
        }

        $sql .= " ORDER BY a.created_at DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getById(int $id): ?array {
        $sql = "SELECT a.*,
                       TRIM(CONCAT(IFNULL(CONCAT(a.title, ' '), ''), a.first_name, ' ', IFNULL(CONCAT(a.middle_name, ' '), ''), a.last_name, IFNULL(CONCAT(' ', a.suffix), ''))) AS full_name,
                       u.username AS created_by_name
                FROM applicants a
                LEFT JOIN users u ON a.created_by = u.id
                WHERE a.id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function create(array $data): int {
        $data = PersonnelFormatting::profile($data);
        $sql = "INSERT INTO applicants
                    (title, first_name, middle_name, last_name, suffix, former_name, date_of_birth,
                     nationality, citizenship_status, additional_citizenship, work_authorization_status,
                     email, phone, secondary_phone, address, address_line, barangay, city, province,
                     postal_code, country, permanent_same_as_current, permanent_address_line,
                     permanent_barangay, permanent_city, permanent_province, permanent_postal_code,
                     permanent_country, created_by)
                VALUES
                    (:title, :first_name, :middle_name, :last_name, :suffix, :former_name, :date_of_birth,
                     :nationality, :citizenship_status, :additional_citizenship, :work_authorization_status,
                     :email, :phone, :secondary_phone, :address, :address_line, :barangay, :city, :province,
                     :postal_code, :country, :permanent_same_as_current, :permanent_address_line,
                     :permanent_barangay, :permanent_city, :permanent_province, :permanent_postal_code,
                     :permanent_country, :created_by)";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'title' => $data['title'] ?: null,
            'first_name'  => trim($data['first_name']),
            'middle_name' => !empty($data['middle_name']) ? trim($data['middle_name']) : null,
            'last_name'   => trim($data['last_name']),
            'suffix' => $data['suffix'] ?: null,
            'former_name' => $data['former_name'] ?: null,
            'date_of_birth' => $data['date_of_birth'] ?: null,
            'nationality' => $data['nationality'] ?: null,
            'citizenship_status' => $data['citizenship_status'] ?: null,
            'additional_citizenship' => $data['additional_citizenship'] ?: null,
            'work_authorization_status' => $data['work_authorization_status'] ?: null,
            'email'       => !empty($data['email']) ? trim($data['email']) : null,
            'phone'       => !empty($data['phone']) ? trim($data['phone']) : null,
            'secondary_phone' => $data['secondary_phone'] ?: null,
            'address'     => !empty($data['address']) ? trim($data['address']) : null,
            'address_line' => $data['address_line'] ?: null,
            'barangay' => $data['barangay'] ?: null,
            'city' => $data['city'] ?: null,
            'province' => $data['province'] ?: null,
            'postal_code' => $data['postal_code'] ?: null,
            'country' => $data['country'] ?: null,
            'permanent_same_as_current' => (int)($data['permanent_same_as_current'] ?? 0),
            'permanent_address_line' => $data['permanent_address_line'] ?: null,
            'permanent_barangay' => $data['permanent_barangay'] ?: null,
            'permanent_city' => $data['permanent_city'] ?: null,
            'permanent_province' => $data['permanent_province'] ?: null,
            'permanent_postal_code' => $data['permanent_postal_code'] ?: null,
            'permanent_country' => $data['permanent_country'] ?: null,
            'created_by'  => isset($data['created_by']) ? (int)$data['created_by'] : null
        ]);

        $applicantId = (int)$this->db->lastInsertId();
        // Provision the repository at registration, including applicants without attachments.
        $repository = __DIR__ . '/../../storage/documents/applicants/' . $applicantId;
        if (!is_dir($repository) && !mkdir($repository, 0750, true) && !is_dir($repository)) {
            throw new RuntimeException('Unable to provision applicant document repository.');
        }
        return $applicantId;
    }

    /**
     * Atomically creates the applicant, initial application, and the existing
     * hiring-process record required by the current workflow.
     */
    public function createWithApplication(array $applicantData, int $positionId, string $employmentType = 'full_time', ?callable $beforeCommit = null): int {
        $applicantData = PersonnelFormatting::profile($applicantData);
        if (!$this->positionExistsAndIsActive($positionId)) {
            throw new InvalidArgumentException('The selected position is not active or does not exist.');
        }
        if (!in_array($employmentType, ['full_time', 'part_time'], true)) {
            throw new InvalidArgumentException('Select a valid employment type.');
        }

        require_once __DIR__.'/../services/ApplicantDuplicateService.php';
        $eligibility=new ApplicantDuplicateService($this->db);
        $eligibility->lockRegistration();
        try {
            $this->db->beginTransaction();

            $result=$eligibility->assertEligible($applicantData+['position_id'=>$positionId]);
            $applicantId=$eligibility->existingApplicant($applicantData,$result);
            if(!$applicantId)$applicantId=$this->create($applicantData);
            $applicationId=$eligibility->insertApplication($applicantId,$positionId,$employmentType);

            // Existing Module 5 workflow bootstrap; no new table/field is introduced.
            $stmtHp = $this->db->prepare("
                INSERT INTO hiring_processes (application_id, current_stage)
                VALUES (:application_id, 'hr_processing')
            ");
            $stmtHp->execute(['application_id' => $applicationId]);
            // Official registration also establishes examination-invitation eligibility.
            $actor=(int)($_SESSION['user']['id'] ?? ($applicantData['created_by'] ?? 0));
            if ($actor > 0) {
                require_once __DIR__.'/../services/ExamInvitationEligibilityService.php';
                ExamInvitationEligibilityService::ensure($this->db,(int)$this->db->lastInsertId(),$actor);
            }

            if ($beforeCommit !== null) {
                $beforeCommit($applicantId, $applicationId);
            }

            $this->db->commit();
            return $applicantId;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            error_log('Applicant::createWithApplication: ' . $e->getMessage());

            if ($e instanceof InvalidArgumentException) {
                throw $e;
            }

            // Surface duplicate-key failures as an intake validation error.
            if ($e instanceof PDOException && (int)$e->errorInfo[1] === 1062) {
                throw new InvalidArgumentException('An application for this applicant and position already exists.');
            }

            throw $e;
        } finally { $eligibility->unlockRegistration(); }
    }

    public function update(int $id, array $data): bool {
        $data = PersonnelFormatting::profile($data);
        $sql = "UPDATE applicants SET
                    title = :title, first_name = :first_name, middle_name = :middle_name,
                    last_name = :last_name, suffix = :suffix, former_name = :former_name,
                    date_of_birth = :date_of_birth, nationality = :nationality,
                    citizenship_status = :citizenship_status, additional_citizenship = :additional_citizenship,
                    work_authorization_status = :work_authorization_status,
                    email = :email, phone = :phone, secondary_phone = :secondary_phone,
                    address = :address, address_line = :address_line, barangay = :barangay,
                    city = :city, province = :province, postal_code = :postal_code, country = :country,
                    permanent_same_as_current = :permanent_same_as_current,
                    permanent_address_line = :permanent_address_line, permanent_barangay = :permanent_barangay,
                    permanent_city = :permanent_city, permanent_province = :permanent_province,
                    permanent_postal_code = :permanent_postal_code, permanent_country = :permanent_country
                WHERE id = :id";

        $stmt = $this->db->prepare($sql);
        return $stmt->execute([
            'id' => $id,
            'title' => $data['title'] ?: null,
            'first_name' => trim($data['first_name']),
            'middle_name' => !empty($data['middle_name']) ? trim($data['middle_name']) : null,
            'last_name' => trim($data['last_name']),
            'suffix' => $data['suffix'] ?: null,
            'former_name' => $data['former_name'] ?: null,
            'date_of_birth' => $data['date_of_birth'] ?: null,
            'nationality' => $data['nationality'] ?: null,
            'citizenship_status' => $data['citizenship_status'] ?: null,
            'additional_citizenship' => $data['additional_citizenship'] ?: null,
            'work_authorization_status' => $data['work_authorization_status'] ?: null,
            'email' => !empty($data['email']) ? trim($data['email']) : null,
            'phone' => !empty($data['phone']) ? trim($data['phone']) : null,
            'secondary_phone' => $data['secondary_phone'] ?: null,
            'address' => !empty($data['address']) ? trim($data['address']) : null,
            'address_line' => $data['address_line'] ?: null,
            'barangay' => $data['barangay'] ?: null,
            'city' => $data['city'] ?: null,
            'province' => $data['province'] ?: null,
            'postal_code' => $data['postal_code'] ?: null,
            'country' => $data['country'] ?: null,
            'permanent_same_as_current' => (int)($data['permanent_same_as_current'] ?? 0),
            'permanent_address_line' => $data['permanent_address_line'] ?: null,
            'permanent_barangay' => $data['permanent_barangay'] ?: null,
            'permanent_city' => $data['permanent_city'] ?: null,
            'permanent_province' => $data['permanent_province'] ?: null,
            'permanent_postal_code' => $data['permanent_postal_code'] ?: null,
            'permanent_country' => $data['permanent_country'] ?: null
        ]);
    }

    public function getApplications(int $applicantId): array {
        $sql = "SELECT app.*, p.name AS position_name,
                       d.id AS department_id, d.name AS department_name,
                       vds.subject_name AS vacancy_subject_name,
                       hp.id AS hiring_process_id, hp.current_stage,
                       td.scheduled_at AS teaching_demo_scheduled_at,
                       td.status AS teaching_demo_status,
                       (SELECT wa.action FROM workflow_actions wa WHERE wa.hiring_process_id = hp.id AND wa.action NOT IN ('WORKFLOW_OUTCOME_NOTICE_INTENT','HR_EXAM_SCHEDULE_CANCELLED') ORDER BY wa.created_at DESC, wa.id DESC LIMIT 1) AS latest_workflow_action,
                   (SELECT wa.from_stage FROM workflow_actions wa WHERE wa.hiring_process_id=hp.id AND wa.action IN ('HR_DIRECT_REJECTION','PROGRAM_HEAD_DIRECT_REJECTION','ACADEMIC_HEAD_DIRECT_REJECTION','SCHOOL_ADMIN_DIRECT_REJECTION','APPLICANT_MARKED_DORMANT') ORDER BY wa.id DESC LIMIT 1) AS closed_from_stage,
                       (SELECT id FROM applications successor WHERE successor.previous_application_id=app.id) AS reactivated_application_id,
                       (SELECT GROUP_CONCAT(wa.from_stage) FROM workflow_actions wa WHERE wa.hiring_process_id=hp.id AND wa.action='STAGE_BYPASSED') AS bypassed_stages
                FROM applications app
                JOIN positions p ON app.position_id = p.id
                JOIN departments d ON p.department_id = d.id
                LEFT JOIN recruitment_vacancies rv ON rv.id = app.vacancy_id
                LEFT JOIN department_subjects vds ON vds.id = rv.subject_id
                LEFT JOIN hiring_processes hp ON hp.application_id = app.id
                LEFT JOIN teaching_demos td ON td.hiring_process_id = hp.id
                WHERE app.applicant_id = :applicant_id
                ORDER BY app.applied_at DESC,app.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute(['applicant_id' => $applicantId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getActivePositions(): array {
        $stmt = $this->db->query("
            SELECT p.id, p.name, d.name AS department_name
            FROM positions p
            JOIN departments d ON p.department_id = d.id
            WHERE p.is_active = 1
            ORDER BY d.name, p.name
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createApplication(int $applicantId, int $positionId, string $employmentType = 'full_time'): bool {
        if (!$this->getById($applicantId)) {
            return false;
        }

        if (!$this->positionExistsAndIsActive($positionId)) {
            return false;
        }

        require_once __DIR__.'/../services/ApplicantDuplicateService.php';
        $eligibility=new ApplicantDuplicateService($this->db);
        $eligibility->lockRegistration();
        try {
            $this->db->beginTransaction();
            $profile=$this->getById($applicantId);
            $result=$eligibility->assertEligible($profile+['position_id'=>$positionId]);
            if($eligibility->existingApplicant($profile,$result)!==$applicantId)throw new RuntimeException('Applicant identity requires review.');
            $applicationId=$eligibility->insertApplication($applicantId,$positionId,$employmentType);

            $stmtHp = $this->db->prepare("
                INSERT INTO hiring_processes (application_id, current_stage)
                VALUES (:application_id, 'hr_processing')
            ");
            $stmtHp->execute(['application_id' => $applicationId]);
            $actor=(int)($_SESSION['user']['id'] ?? 0);
            if ($actor > 0) {
                require_once __DIR__.'/../services/ExamInvitationEligibilityService.php';
                ExamInvitationEligibilityService::ensure($this->db,(int)$this->db->lastInsertId(),$actor);
            }

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            error_log('Applicant::createApplication: ' . $e->getMessage());
            return false;
        } finally { $eligibility->unlockRegistration(); }
    }

    /** Link an active application only to a valid, currently unfilled vacancy. */
    public function assignApplicationVacancy(int $applicationId, ?int $vacancyId): bool {
        if ($applicationId <= 0 || ($vacancyId !== null && $vacancyId <= 0)) return false;
        require_once __DIR__ . '/../services/VacancyAutoAssignmentService.php';
        $lookup = $this->db->prepare("SELECT position_id FROM applications WHERE id = ? AND status = 'active' LIMIT 1");
        $lookup->execute([$applicationId]);
        $positionId = $lookup->fetchColumn();
        if ($positionId === false) return false;
        if ($vacancyId !== null) {
            $candidates = VacancyAutoAssignmentService::availableForPosition($this->db, (int)$positionId, $this->db->inTransaction());
            if (!in_array($vacancyId, array_map(static fn($v) => (int)$v['id'], $candidates), true)) return false;
        }
        $stmt = $this->db->prepare("UPDATE applications SET vacancy_id = :vacancy WHERE id = :id AND status = 'active'");
        $stmt->execute(['vacancy' => $vacancyId, 'id' => $applicationId]);
        if ($stmt->rowCount() > 0) return true;
        $unchanged = $this->db->prepare("SELECT id FROM applications WHERE id = :id AND vacancy_id <=> :vacancy AND status = 'active'");
        $unchanged->execute(['id' => $applicationId, 'vacancy' => $vacancyId]);
        return (bool)$unchanged->fetchColumn();
    }

    /** Vacancies shown to HR are subject-linked and have available capacity. */
    public function getAssignableVacancies(int $positionId): array {
        require_once __DIR__ . '/../services/VacancyAutoAssignmentService.php';
        return VacancyAutoAssignmentService::availableForPosition($this->db, $positionId);
    }

    public function updateApplicationEmploymentType(int $applicationId, string $employmentType): bool {
        if ($applicationId <= 0 || !in_array($employmentType, ['full_time', 'part_time'], true)) {
            return false;
        }

        $stmt = $this->db->prepare("
            UPDATE applications
            SET employment_type = :employment_type
            WHERE id = :application_id
        ");
        return $stmt->execute([
            'employment_type' => $employmentType,
            'application_id' => $applicationId
        ]);
    }

    public function updateApplicationStatus(int $applicationId, string $status): bool {
        $validStatuses = ['active', 'hired', 'rejected', 'withdrawn'];
        if (!in_array($status, $validStatuses, true)) {
            return false;
        }

        $sql = "UPDATE applications SET status = :status WHERE id = :id";
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([
            'status' => $status,
            'id'     => $applicationId
        ]);
    }

    public function getApplicationId(int $applicantId, int $positionId): ?int {
        $stmt = $this->db->prepare("
            SELECT id
            FROM applications
            WHERE applicant_id = ?
              AND position_id = ?
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$applicantId, $positionId]);

        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    public function applicationExists(int $applicantId, int $positionId): bool {
        $sql = "SELECT COUNT(*)
                FROM applications
                WHERE applicant_id = :applicant_id
                  AND position_id = :position_id";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            'applicant_id' => $applicantId,
            'position_id'  => $positionId
        ]);

        return (int)$stmt->fetchColumn() > 0;
    }

    private function positionExistsAndIsActive(int $positionId): bool {
        $stmt = $this->db->prepare("
            SELECT 1
            FROM positions
            WHERE id = ?
              AND is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$positionId]);
        return (bool)$stmt->fetchColumn();
    }


}
