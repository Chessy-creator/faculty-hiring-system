<?php
require_once __DIR__ . "/../helpers/form-options.php";
/**
 * Applicant Controller
 * Manages applicant registration, editing, profile views, and applications.
 */

require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../helpers/permissions.php';
require_once __DIR__ . '/../helpers/access.php';
require_once __DIR__ . '/../helpers/validation.php';
require_once __DIR__ . '/../helpers/csrf.php';
require_once __DIR__ . '/../models/Applicant.php';
require_once __DIR__ . '/../models/Faculty.php';
require_once __DIR__ . '/../models/AuditLog.php';
require_once __DIR__ . '/../services/ApplicantCommunicationService.php';
require_once __DIR__ . '/../services/ManualRegistrationArtifactsService.php';

class ApplicantController {
    private PDO $db;
    private Applicant $applicantModel;
    private Faculty $facultyModel;
    private AuditLog $auditLog;

    public function __construct(PDO $dbConnection) {
        $this->db = $dbConnection;
        $this->applicantModel = new Applicant($dbConnection);
        $this->facultyModel = new Faculty($dbConnection);
        $this->auditLog = new AuditLog();
    }

    private function currentUserId(): int {
        $id = $_SESSION['user']['id'] ?? null;
        if ($id === null || !ctype_digit((string)$id) || (int)$id <= 0) {
            throw new RuntimeException('Authenticated user session is invalid.');
        }

        return (int)$id;
    }

    private function authorizeIntake(): void {
        AuthMiddleware::check();

        if (!hasRole('HR')) {
            $_SESSION['flash_error'] = 'Unauthorized operation for your current role.';
            header('Location: ' . BASE_URL . '/modules/module2-profile/applicants.php');
            exit;
        }
    }

    public function index(): array {
        AuthMiddleware::check();

        $filters = [
            'search' => trim((string)($_GET['search'] ?? '')),
            'department_id' => $_GET['department_id'] ?? ''
        ];

        if (!in_array(accessRole(), ['hr','program head','academic head','school administrator'], true)) requireRecordAccess(false);
        // All recruitment roles in this directory can view registered applicant profiles.
        // School Administrator access is read-only and no longer depends on workflow stage.
        $applicants = $this->applicantModel->getAll($filters);

        $stmt = $this->db->query("
            SELECT id, name
            FROM departments
            WHERE is_active = 1
            ORDER BY name ASC
        ");
        $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'applicants' => $applicants,
            'departments' => $departments,
            'filters' => $filters
        ];
    }

    public function view(int $id): array {
        AuthMiddleware::check();

        requireRecordAccess(canViewApplicant($this->db, (int)$id));
        $applicant = $this->applicantModel->getById($id);
        if (!$applicant) {
            $_SESSION['flash_error'] = 'Applicant record not found.';
            header('Location: ' . BASE_URL . '/modules/module2-profile/applicants.php');
            exit;
        }

        // Show the complete application history within an authorized applicant profile.
        // Editing remains restricted to HR by the existing action handlers and views.
        $applications = $this->applicantModel->getApplications($id);
        $facultyRecord = $this->facultyModel->getByApplicantId($id);
        $allPositions = $this->applicantModel->getActivePositions();

        return [
            'applicant' => $applicant,
            'applications' => $applications,
            'facultyRecord' => $facultyRecord,
            'allPositions' => $allPositions
        ];
    }

    /** Collect optional applicant profile fields and maintain the legacy full-address field. */
    private function collectApplicantProfile(array $input): array {
        $keys = [
            'title', 'suffix', 'former_name', 'date_of_birth', 'nationality',
            'citizenship_status', 'additional_citizenship', 'work_authorization_status',
            'secondary_phone', 'address_line', 'barangay', 'city', 'province',
            'postal_code', 'country', 'permanent_address_line', 'permanent_barangay',
            'permanent_city', 'permanent_province', 'permanent_postal_code', 'permanent_country'
        ];
        $profile = [];
        foreach ($keys as $key) {
            $profile[$key] = PersonnelFormatting::field($key,(string)($input[$key] ?? ''));
        }

        $profile['permanent_same_as_current'] = !empty($input['permanent_same_as_current']) ? 1 : 0;
        if ($profile['date_of_birth'] !== '') {
            $date = DateTime::createFromFormat('!Y-m-d', $profile['date_of_birth']);
            if (!$date || $date->format('Y-m-d') !== $profile['date_of_birth'] || $date > new DateTime('today')) {
                $profile['date_of_birth_error'] = 'Please provide a valid date of birth that is not in the future.';
            }
        }

        if ($profile['permanent_same_as_current']) {
            $profile['permanent_address_line'] = $profile['address_line'];
            $profile['permanent_barangay'] = $profile['barangay'];
            $profile['permanent_city'] = $profile['city'];
            $profile['permanent_province'] = $profile['province'];
            $profile['permanent_postal_code'] = $profile['postal_code'];
            $profile['permanent_country'] = $profile['country'];
        }

        $addressParts = array_filter([
            $profile['address_line'], $profile['barangay'] !== '' ? 'Barangay ' . $profile['barangay'] : '',
            $profile['city'], $profile['province'], $profile['postal_code']
        ], static fn($value) => $value !== '');
        if ($addressParts && $profile['country'] !== '') {
            $addressParts[] = $profile['country'];
        }
        $profile['address'] = implode(', ', $addressParts);

        return $profile;
    }

    public function create(): array {
        $this->authorizeIntake();

        $errors = [];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (ManualRegistrationArtifactsService::requestTooLarge()) {
                return ['errors'=>['The registration request exceeds the server upload limit. Reduce the total document size and re-enter the form. No applicant was registered.'], 'positions'=>$this->applicantModel->getActivePositions()];
            }
            verifyCsrfToken($_POST['_csrf_token'] ?? null);
            $fallbackReason = trim((string)($_POST['fallback_reason'] ?? ''));
            if (!in_array($fallbackReason, ['walk_in', 'outlook_unavailable', 'other_exception'], true)) {
                $errors[] = 'Select a valid reason for exceptional manual registration.';
            }
            $firstName = PersonnelFormatting::field('first_name',(string)($_POST['first_name'] ?? ''));
            $middleName = PersonnelFormatting::field('middle_name',(string)($_POST['middle_name'] ?? ''));
            $lastName = PersonnelFormatting::field('last_name',(string)($_POST['last_name'] ?? ''));
            $email = PersonnelFormatting::field('email',(string)($_POST['email'] ?? ''));
            $contactInput = $_POST;
            $errors = array_merge($errors, fhsValidateContactFields($contactInput));
            $phone = trim((string)($contactInput['phone'] ?? ''));
            $profile = $this->collectApplicantProfile($contactInput);
            $address = $profile['address'];
            if (!empty($profile['date_of_birth_error'])) { $errors[] = $profile['date_of_birth_error']; }
            unset($profile['date_of_birth_error']);
            $positionId = (int)($_POST['position_id'] ?? 0);
            $employmentType = (string)($_POST['employment_type'] ?? '');
            $registrationInstructions = trim((string)($_POST['registration_instructions'] ?? ''));
            $artifacts = new ManualRegistrationArtifactsService($this->db);
            $pisFields = $artifacts->profileFields($contactInput);
            foreach (['gender','civil_status'] as $field) {
                if (!fhsChoiceAllowed($_POST[$field] ?? '',fhsPersonnelChoices($field))) {
                    $errors[] = 'Select a valid '.str_replace('_',' ',$field).'.';
                }
            }

            if ($firstName === '') {
                $errors[] = 'First name is required.';
            }

            if ($lastName === '') {
                $errors[] = 'Last name is required.';
            }

            if ($email === '') {
                $errors[] = 'An email address is required for duplicate prevention. Resolve missing contact details before registration.';
            } elseif (!validateEmail($email)) {
                $errors[] = 'Please provide a valid email address.';
            }

            if ($email !== '' && $registrationInstructions === '') {
                $errors[] = 'Applicant-facing registration / HR test instructions are required when an applicant email is provided.';
            }

            if ($positionId <= 0) {
                $errors[] = 'An initial position applied for must be selected.';
            }
            if (!in_array($employmentType, ['full_time', 'part_time'], true)) {
                $errors[] = 'Select a valid employment type.';
            }

            if (!$errors) {
                try { $validatedDocuments = $artifacts->validateFiles($_FILES, $_POST); }
                catch (ManualRegistrationUploadException $uploadError) { $errors[] = $uploadError->getMessage(); }
                catch (Throwable $uploadError) { error_log('Manual registration upload validation: '.$uploadError->getMessage()); $errors[] = 'Unable to validate the selected documents. Contact the system administrator if the problem persists.'; }
            }

            if (!$errors) {
                $registrationCommitted = false;
                try {
                    $userId = $this->currentUserId();

                    $applicantData = [
                        'first_name'  => $firstName,
                        'middle_name' => $middleName,
                        'last_name'   => $lastName,
                        'email'       => $email,
                        'phone'       => $phone,
                        'address'     => $address,
                        'created_by'  => $userId
                    ] + $profile;
                    $applicantId = $this->applicantModel->createWithApplication(
                        $applicantData, $positionId, $employmentType,
                        function (int $id) use ($artifacts, $userId, $applicantData, $pisFields, $validatedDocuments): void {
                            $check = $this->db->prepare('SELECT id FROM applicants WHERE LOWER(email)=LOWER(?) AND id<>? LIMIT 1');
                            $check->execute([$applicantData['email'], $id]);
                            if ($check->fetchColumn()) throw new RuntimeException('Duplicate applicant email detected.');
                            $artifacts->save($id,$userId,array_merge($applicantData,$pisFields),$validatedDocuments);
                        }
                    );

                    $registrationCommitted = true;
                    $artifacts->committed();
                    $applicationId = $this->applicantModel->getApplicationId(
                        $applicantId,
                        $positionId
                    );

                    $this->auditLog->log(
                        $userId,
                        'APPLICANT_CREATED',
                        'applicants',
                        $applicantId,
                        "Exceptional manual registration ({$fallbackReason}): {$firstName} {$lastName}"
                    );

                    $notificationSent = null;
                    $notificationError = null;
                    if ($applicationId !== null && $registrationInstructions !== '' && $email !== '') {
                        try {
                            $workflowStmt = $this->db->prepare('SELECT id FROM hiring_processes WHERE application_id = :application_id LIMIT 1');
                            $workflowStmt->execute(['application_id' => $applicationId]);
                            $processId = (int)$workflowStmt->fetchColumn();
                            if ($processId > 0) {
                                $processStmt = $this->db->prepare('SELECT hp.id, hp.current_stage, a.id AS application_id, app.email FROM hiring_processes hp JOIN applications a ON hp.application_id = a.id JOIN applicants app ON a.applicant_id = app.id WHERE hp.id = :id LIMIT 1');
                                $processStmt->execute(['id' => $processId]);
                                $process = $processStmt->fetch(PDO::FETCH_ASSOC);
                                if ($process) {
                                    $communication = new ApplicantCommunicationService($this->db);
                                    $delivery = $communication->queueAndSend(
                                        $process,
                                        $userId,
                                        'hr_processing',
                                        'APPLICANT_REGISTERED',
                                        'Faculty Application Registration - HR Test Instructions',
                                        'Dear ' . trim($firstName . ' ' . $lastName) . ",\n\nYour faculty application has been registered successfully.\n\nHR Test / Initial Instructions:\n" . trim($registrationInstructions) . "\n\nPlease keep this message for your reference. If you need clarification, contact the HR Office through the official contact information provided by the institution.\n\nRegards,\nHR Office\nFaculty Hiring & Qualification System",
                                        'APPLICANT_REGISTERED:' . strtolower(trim($email)) . ':' . sha1(trim($registrationInstructions)),
                                        null
                                    );
                                    $notificationSent = (bool)$delivery['sent'];
                                }
                            }
                        } catch (Throwable $mailError) {
                            $notificationSent = false;
                            $notificationError = $mailError->getMessage();
                            error_log('ApplicantController::create notification: ' . $mailError->getMessage());
                        }
                    }

                    if ($applicationId !== null) {
                        $this->auditLog->log(
                            $userId,
                            'APPLICATION_CREATED',
                            'applications',
                            $applicationId,
                            "Created application for applicant #{$applicantId} and position #{$positionId}"
                        );
                    }

                    if ($notificationSent === true) {
                        $_SESSION['flash_success'] = 'Applicant successfully registered and the initial HR instructions email was sent.';
                    } else {
                        $_SESSION['flash_success'] = 'Applicant successfully registered and application submitted.';
                    }
                    if ($registrationInstructions !== '' && $email !== '' && $notificationSent === false) {
                        $_SESSION['flash_warning'] = 'Applicant was registered, but the registration email could not be sent. Check the SMTP configuration and notification history.';
                    }
                    header(
                        'Location: ' .
                        BASE_URL .
                        '/modules/module2-profile/applicant-view.php?id=' .
                        $applicantId
                    );
                    exit;
                } catch (Throwable $e) {
                    if ($registrationCommitted) {
                        // Never remove stored files after the applicant transaction has committed.
                        error_log('ApplicantController::create post-registration: ' . $e->getMessage());
                        $_SESSION['flash_success'] = 'Applicant successfully registered and application submitted.';
                        $_SESSION['flash_warning'] = 'A subsequent registration operation could not be completed. Review the audit log and communication history before retrying any email.';
                        header('Location: ' . BASE_URL . '/modules/module2-profile/applicant-view.php?id=' . $applicantId);
                        exit;
                    }
                    $artifacts->cleanup();
                    error_log('ApplicantController::create: ' . $e->getMessage());
                    $errors[] = ($e instanceof InvalidArgumentException || $e instanceof ManualRegistrationUploadException)
                        ? $e->getMessage()
                        : 'Unable to register the applicant and application. No partial intake record was saved. Check the system diagnostic log.';
                }
            }
        }

        return [
            'errors' => $errors,
            'positions' => $this->applicantModel->getActivePositions()
        ];
    }

    public function edit(int $id): array {
        $this->authorizeIntake();

        $applicant = $this->applicantModel->getById($id);
        if (!$applicant) {
            $_SESSION['flash_error'] = 'Applicant not found.';
            header('Location: ' . BASE_URL . '/modules/module2-profile/applicants.php');
            exit;
        }

        $errors = [];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $firstName = PersonnelFormatting::field('first_name',(string)($_POST['first_name'] ?? ''));
            $middleName = PersonnelFormatting::field('middle_name',(string)($_POST['middle_name'] ?? ''));
            $lastName = PersonnelFormatting::field('last_name',(string)($_POST['last_name'] ?? ''));
            $email = PersonnelFormatting::field('email',(string)($_POST['email'] ?? ''));
            $contactInput = $_POST;
            $errors = array_merge($errors, fhsValidateContactFields($contactInput));
            $phone = trim((string)($contactInput['phone'] ?? ''));
            $profile = $this->collectApplicantProfile($contactInput);
            $address = $profile['address'];
            if (!empty($profile['date_of_birth_error'])) { $errors[] = $profile['date_of_birth_error']; }
            unset($profile['date_of_birth_error']);

            if ($firstName === '') {
                $errors[] = 'First name is required.';
            }

            if ($lastName === '') {
                $errors[] = 'Last name is required.';
            }

            if ($email !== '' && !validateEmail($email)) {
                $errors[] = 'Please provide a valid email address.';
            }

            if (!$errors) {
                try {
                    $updated = $this->applicantModel->update($id, [
                        'first_name'  => $firstName,
                        'middle_name' => $middleName,
                        'last_name'   => $lastName,
                        'email'       => $email,
                        'phone'       => $phone,
                        'address'     => $address
                    ] + $profile);

                    if ($updated) {
                        $this->auditLog->log(
                            $this->currentUserId(),
                            'APPLICANT_UPDATED',
                            'applicants',
                            $id,
                            "Updated applicant #{$id}"
                        );

                        $_SESSION['flash_success'] = 'Applicant information updated successfully.';
                        header(
                            'Location: ' .
                            BASE_URL .
                            '/modules/module2-profile/applicant-view.php?id=' .
                            $id
                        );
                        exit;
                    }

                    $errors[] = 'No applicant changes were saved.';
                } catch (Throwable $e) {
                    error_log('ApplicantController::edit: ' . $e->getMessage());
                    $errors[] = 'Failed to update applicant information.';
                }
            }
        }

        return [
            'applicant' => $applicant,
            'errors' => $errors
        ];
    }

    private function redirectToApplicant(int $applicantId): void {
        header(
            'Location: ' .
            BASE_URL .
            '/modules/module2-profile/applicant-view.php?id=' .
            $applicantId
        );
        exit;
    }

    /** One audited/CSRF-protected save for employment type and vacancy. */
    public function updateApplicationSettings(): void {
        $this->authorizeIntake();
        $applicantId = (int)($_POST['applicant_id'] ?? 0);
        $applicationId = (int)($_POST['application_id'] ?? 0);
        $type = (string)($_POST['employment_type'] ?? '');
        $rawVacancy = (string)($_POST['vacancy_id'] ?? '');
        $csrf = (string)($_POST['csrf'] ?? '');
        $expected = (string)($_SESSION['vacancy_assignment_csrf'] ?? '');
        if (!$expected || !hash_equals($expected, $csrf) || $applicantId <= 0 || $applicationId <= 0
            || !in_array($type, ['full_time', 'part_time'], true)
            || ($rawVacancy !== '' && (!ctype_digit($rawVacancy) || (int)$rawVacancy <= 0))) {
            $_SESSION['flash_error'] = 'Invalid application update request. Refresh the page and try again.';
            $this->redirectToApplicant($applicantId);
        }
        try {
            $this->db->beginTransaction();
            $stmt = $this->db->prepare('SELECT id, status, employment_type, vacancy_id FROM applications WHERE id = ? AND applicant_id = ? FOR UPDATE');
            $stmt->execute([$applicationId, $applicantId]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) throw new RuntimeException('Application not found for this applicant.');
            if ($existing['status']==='dormant') throw new RuntimeException('Dormant hiring attempts are historical records. Reactivate the applicant to update the new attempt.');

            $oldType = $existing['employment_type'] ?? null;
            $oldVacancy = $existing['vacancy_id'] !== null ? (int)$existing['vacancy_id'] : null;
            $newVacancy = $rawVacancy === '' ? null : (int)$rawVacancy;
            if ($existing['status'] === 'active') {
                if (!$this->applicantModel->assignApplicationVacancy($applicationId, $newVacancy)) {
                    throw new RuntimeException('The vacancy does not match this position, is unavailable, or has no remaining slots.');
                }
            } elseif ($oldVacancy !== $newVacancy) {
                // Completed applications keep the staffing link used at hiring.
                throw new RuntimeException('A completed application cannot change its vacancy assignment.');
            }
            if (!$this->applicantModel->updateApplicationEmploymentType($applicationId, $type)) {
                throw new RuntimeException('Unable to update employment type.');
            }
            $this->db->commit();

            if ($oldType !== $type || ($existing['status'] === 'active' && $oldVacancy !== $newVacancy)) {
                $this->auditLog->log($this->currentUserId(), 'APPLICATION_SETTINGS_UPDATED', 'applications', $applicationId,
                    'Updated application #' . $applicationId . ' employment type and staffing vacancy.');
            }
            $_SESSION['flash_success'] = 'Application details saved.';
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($e instanceof RuntimeException) {
                $_SESSION['flash_error'] = $e->getMessage();
            } else {
                error_log('ApplicantController::updateApplicationSettings: ' . $e->getMessage());
                $_SESSION['flash_error'] = 'Unable to save application details.';
            }
        }
        $this->redirectToApplicant($applicantId);
    }

}
