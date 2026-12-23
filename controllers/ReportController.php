<?php

namespace app\controllers;

use Yii;
use yii\base\DynamicModel;
use yii\data\ActiveDataProvider;
use yii\data\Pagination;
use yii\db\Query;
use yii\helpers\FileHelper;
use yii\helpers\Html;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\UploadedFile;
use app\models\ResearchProject;
use app\models\ProgressReport;
use app\models\ReportPublication;
use app\models\ReportIpFiling;
use app\models\ReportAttachment;
use app\models\ReportNotification;
use app\models\Admin;
use app\helpers\DateHelper;
use app\helpers\PdfHelper;
use app\helpers\ThaiDate;
use app\services\ProjectSourceService;
use app\services\ReminderService;
use Mpdf\Output\Destination;

class ReportController extends SecureController
{
    /** ขนาดสูงสุดต่อไฟล์แนบ (ทั้ง attachments[] และไฟล์แนบรายข้อ 6.1/6.2) — ต้องไม่เกิน upload_max_filesize ใน docker/php/uploads.ini */
    public const MAX_UPLOAD_BYTES = 50 * 1024 * 1024;

    /**
     * rule ของ FileValidator ชุดเดียวกันทุกจุดที่ตรวจไฟล์ PDF แนบ — แปลข้อความ error เป็นไทยเอง
     * (default ของ Yii เป็นภาษาอังกฤษ) ตัวแปร {file}/{formattedLimit} Yii แทนค่าให้เอง
     */
    private static function pdfFileRule(array $extra = []): array
    {
        return array_merge([
            'extensions' => 'pdf',
            'mimeTypes' => 'application/pdf',
            'checkExtensionByMimeType' => true,
            'maxSize' => self::MAX_UPLOAD_BYTES,
            'tooBig' => 'ไฟล์ "{file}" มีขนาดใหญ่เกินกำหนด (ต้องไม่เกิน {formattedLimit})',
            'tooMany' => 'แนบไฟล์ได้ไม่เกิน {limit} ไฟล์',
            'wrongExtension' => 'ไฟล์ "{file}" ไม่ใช่ PDF (รองรับเฉพาะนามสกุล .pdf)',
            'wrongMimeType' => 'ไฟล์ "{file}" ไม่ใช่ไฟล์ PDF จริง',
        ], $extra);
    }

    public function actionIndex()
    {
        // หน้านี้ (รายการโครงการ — ทุกโครงการในระบบ) ย้ายเข้ากลุ่มเมนู ADMIN แล้ว จำกัดสิทธิ์จริง
        // ต่างจาก actionMyReports() ที่ผู้ใช้ทั่วไปยังเข้าดูรายงานของตัวเองได้ตามปกติ
        if (!Admin::isEmailAdmin((string) Yii::$app->session->get('sso_email'))) {
            Yii::$app->session->setFlash('error', 'คุณไม่มีสิทธิ์เข้าถึงหน้านี้ (สำหรับผู้ดูแลระบบเท่านั้น)');
            return $this->redirect(['/report/my-reports']);
        }

        $defaultStart = date('Y-m-01');
        $defaultEnd = date('Y-m-d');

        $startDate = DateHelper::parseOrDefault(Yii::$app->request->get('start_date'), $defaultStart);
        $endDate = DateHelper::parseOrDefault(Yii::$app->request->get('end_date'), $defaultEnd);

        // สลับให้ start <= end เสมอ เผื่อผู้ใช้กรอกช่วงกลับด้าน
        if ($startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $search = trim((string) Yii::$app->request->get('search', ''));

        // หนึ่งแถวต่อหนึ่งโครงการ (ไม่ใช่ต่อรายงาน) — โครงการเดียวส่งหลายฉบับในช่วงเดียวกันได้
        // รหัสโครงการ (project_code) มาจากรายงานฉบับล่าสุดของ oid นั้น — เป็นข้อมูลที่ผู้ใช้กรอก
        // เอง อยู่ใน progress_reports ไม่ใช่ oid ภายในของเราใน research_projects
        $query = (new Query())
            ->select([
                'rp.oid',
                'rp.oname',
                'rp.m_pro_th',
                'project_code' => '(SELECT pr2.project_code FROM {{%progress_reports}} pr2'
                    . ' WHERE pr2.oid = rp.oid ORDER BY pr2.created_at DESC LIMIT 1)',
                'latest_status' => '(SELECT pr3.status FROM {{%progress_reports}} pr3'
                    . ' WHERE pr3.oid = rp.oid ORDER BY pr3.created_at DESC LIMIT 1)',
                'report_count' => 'COUNT(pr.id)',
                'latest_submitted_at' => 'MAX(pr.created_at)',
            ])
            ->from(['pr' => '{{%progress_reports}}'])
            ->innerJoin(['rp' => '{{%research_projects}}'], 'rp.oid = pr.oid')
            ->where(['between', 'pr.created_at', $startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->groupBy(['rp.oid', 'rp.oname', 'rp.m_pro_th']);

        // ค้นหาจากชื่อโครงการ (research_projects.oname) หรือรหัสโครงการ (progress_reports.project_code
        // เช่น "จส.มข. 7/61") — ไม่ใช่ oid ภายในของระบบเรา
        if ($search !== '') {
            $query->andWhere(['or',
                ['like', 'rp.oname', $search],
                ['like', 'pr.project_code', $search],
            ]);
        }

        // ->count() บน Query ที่มี groupBy() จะได้จำนวนต่อกลุ่ม ไม่ใช่จำนวนกลุ่มทั้งหมด ต้อง clone
        // คิวรีเดิม (ก่อนใส่ orderBy/limit) มาห่อเป็น derived table แล้วนับอีกชั้นเพื่อให้ได้จำนวน
        // โครงการทั้งหมดที่จะใช้คำนวณ pagination
        $countQuery = clone $query;
        $totalCount = (new Query())->from(['t' => $countQuery])->count();

        $pagination = new Pagination([
            'totalCount' => $totalCount,
            'pageSize' => 25,
        ]);

        $projects = $query
            ->orderBy(['latest_submitted_at' => SORT_DESC])
            ->offset($pagination->offset)
            ->limit($pagination->limit)
            ->all();

        // โครงการที่ยังไม่มีรายงานเลยสักฉบับ — INNER JOIN ด้านบนไม่มีทางแสดงกลุ่มนี้ได้
        // (ไม่มีแถว progress_reports ให้ join) จึงต้องคิวรีแยกต่างหาก ไม่กรองตามช่วงวันที่/คำค้นหา
        // เพราะยังไม่มีรายงานให้กรองตามวันที่ หรือรหัสโครงการที่จะค้นหาเลย
        // pageParam แยกจาก pagination ของตารางบน ("page") กันไม่ให้เลขหน้าชนกันเวลาทั้งสองตาราง
        // อยู่ในหน้าเดียวกัน
        $projectsWithoutReportsProvider = new ActiveDataProvider([
            'query' => ResearchProject::find()
                ->where(
                    'NOT EXISTS (SELECT 1 FROM {{%progress_reports}} pr WHERE pr.oid = {{%research_projects}}.[[oid]])'
                )
                ->orderBy(['oname' => SORT_ASC]),
            'pagination' => [
                'pageParam' => 'no-report-page',
                'pageSize' => 25,
            ],
            'sort' => false,
        ]);
        $projectsWithoutReports = $projectsWithoutReportsProvider->getModels();

        return $this->render('index', [
            'projects' => $projects,
            'pagination' => $pagination,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'search' => $search,
            'projectsWithoutReports' => $projectsWithoutReports,
            'projectsWithoutReportsProvider' => $projectsWithoutReportsProvider,
        ]);
    }

    /**
     * รายงานทั้งหมดที่ผู้ใช้ที่ login อยู่เป็นคนส่งเอง (submitted_by_email ตรงกับ session) —
     * ต่างจาก actionIndex() ซึ่งแสดงเป็นรายโครงการ (group by oid) หน้านี้แสดงเป็นรายฉบับรายงาน
     */
    public function actionMyReports()
    {
        $reportsProvider = new ActiveDataProvider([
            'query' => ProgressReport::find()
                ->where(['submitted_by_email' => (string) Yii::$app->session->get('sso_email')])
                ->with('researchProject'),
            'pagination' => [
                'pageSize' => 25,
            ],
            'sort' => [
                // "ลำดับ" ในหน้า my-reports.php ผูกกับ id (ตัวเลขเรียงตามลำดับที่ส่งจริง) —
                // ให้ผู้ใช้สลับดูได้ทั้งเก่าสุดก่อน/ใหม่สุดก่อน โดยไม่ต้องมีคอลัมน์แยกที่ sort เองไม่ได้
                'attributes' => ['id', 'created_at'],
                'defaultOrder' => ['created_at' => SORT_DESC],
            ],
        ]);

        return $this->render('my-reports', [
            'reports' => $reportsProvider->getModels(),
            'reportsProvider' => $reportsProvider,
        ]);
    }

    public function actionCreate($oid)
    {
        $isPost = Yii::$app->request->isPost;
        $existedBefore = ResearchProject::find()->where(['oid' => $oid])->exists();

        $project = ProjectSourceService::fetchAndUpsert($oid);
        if (!$project) {
            throw new NotFoundHttpException('ไม่พบโครงการนี้ หรือระบบต้นทางไม่ตอบสนอง');
        }

        // แสดง flash เฉพาะตอนเปิดฟอร์มครั้งแรก (GET) — ไม่ต้องซ้ำทุกครั้งที่กด "ส่งรายงาน" แล้ว validate ไม่ผ่าน
        if (!$isPost) {
            Yii::$app->session->setFlash(
                'success',
                $existedBefore
                    ? 'อัปเดตข้อมูลโครงการจากระบบ iacuc.kku.ac.th เรียบร้อยแล้ว'
                    : 'บันทึกข้อมูลโครงการใหม่จากระบบ iacuc.kku.ac.th เรียบร้อยแล้ว'
            );
        }

        $model = new ProgressReport();
        $model->oid = $project->oid;
        $model->pi_name = trim((string) $project->m_pro_th . ($project->m_pro_dept_th ? ' (' . $project->m_pro_dept_th . ')' : ''));
        $model->project_name_th = (string) $project->oname;
        $model->project_name_en = (string) $project->oname_en;
        $model->meeting_ref = trim(sprintf('วันที่ %s', ThaiDate::format($project->meeting_date)));
        $model->project_code = (string) ($project->getRawData()['meet_summary'] ?? '');

        $rawProjectData = $project->getRawData();
        $model->animal_requested_male = (int) ($rawProjectData['male_total'] ?? 0);
        $model->animal_requested_female = (int) ($rawProjectData['female_total'] ?? 0);
        $model->animal_requested_note = $project->getApprovedAnimalSummaryText();
        $model->animal_used_unit = 'head';
        $model->post_study_handling = 'as_approved';

        $model->submitted_by_email = (string) Yii::$app->session->get('sso_email');
        $model->status_flag = 'submitted';

        $publications = [new ReportPublication()];
        $ipFilings = [new ReportIpFiling()];
        $attachmentErrors = [];

        // ถ้าขนาดรวมของทั้ง request เกิน post_max_size PHP จะทิ้ง $_POST/$_FILES ทั้งหมดเงียบๆ (ไม่มี error
        // ให้จับ) ฟอร์มจะโหลดกลับมาว่างเหมือนไม่ได้ส่งอะไร — ตรวจจากสัญญาณนี้ (POST ที่ไม่ว่างตามหัว
        // CONTENT_LENGTH แต่ได้ข้อมูลกลับมาเป็นศูนย์) แล้วแจ้งเหตุผลที่ถูกต้องแทน
        if ($isPost && empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $postLimit = ini_parse_quantity((string) ini_get('post_max_size'));
            Yii::$app->session->setFlash('error', sprintf(
                'ขนาดไฟล์แนบรวมทั้งหมดเกินกำหนด (รวมกันต้องไม่เกิน %d MB และแต่ละไฟล์ต้องไม่เกิน %d MB) — ไม่มีการบันทึกรายงาน กรุณาลดจำนวน/ขนาดไฟล์แล้วส่งใหม่',
                (int) floor($postLimit / 1048576),
                (int) (self::MAX_UPLOAD_BYTES / 1048576)
            ));
        }

        if ($model->load(Yii::$app->request->post())) {
            // ข้อ 3.1 ห้ามแก้ไขจากฟอร์ม — ต้องอ้างอิงข้อมูลที่อนุมัติจากระบบ iacuc.kku.ac.th เท่านั้น
            // บังคับค่าฝั่งเซิร์ฟเวอร์ทับสิ่งที่โพสต์มาเสมอ (readonly ใน view เป็นแค่ UI hint,
            // กันไม่ให้ผู้ใช้แก้ไขผ่าน DOM/ยิง POST ตรงมาเปลี่ยนตัวเลขที่อนุมัติได้จริง ๆ)
            $model->animal_requested_male = (int) ($rawProjectData['male_total'] ?? 0);
            $model->animal_requested_female = (int) ($rawProjectData['female_total'] ?? 0);
            $model->animal_requested_note = $project->getApprovedAnimalSummaryText();

            $publications = $this->buildSubModels(
                ReportPublication::class,
                (array) Yii::$app->request->post('ReportPublication', [])
            );
            $ipFilings = $this->buildSubModels(
                ReportIpFiling::class,
                (array) Yii::$app->request->post('ReportIpFiling', [])
            );

            // เอกสารแนบ (PDF) — ไม่ใช่ attribute ของ ProgressReport เองจึงตรวจสอบแยกผ่าน
            // DynamicModel ชั่วคราว ใช้ FileValidator ของ Yii2 (เช็คทั้งนามสกุลและ MIME
            // type จริงของไฟล์ ไม่ใช่เชื่อชื่อไฟล์จากฝั่ง client เฉย ๆ)
            $attachmentFiles = UploadedFile::getInstancesByName('attachments');
            $attachmentsModel = new DynamicModel(['attachments' => $attachmentFiles]);
            $attachmentsModel->addRule('attachments', 'file', self::pdfFileRule([
                'maxFiles' => 10,
                'skipOnEmpty' => true,
            ]));

            $valid = $model->validate();
            $valid = $attachmentsModel->validate() && $valid;
            $attachmentErrors = $attachmentsModel->getErrors('attachments');

            // เช็คซ้ำฝั่งเซิร์ฟเวอร์ว่าติ๊กรับรองครบ 2 ข้อในหน้าตรวจสอบ (modal) จริง — checkbox ทั้งสอง
            // ไม่ใช่ attribute ของโมเดลไหนเลย เป็นแค่ input ธรรมดาในฟอร์มเดียวกัน (ดู create.php)
            // ต้องเช็คตรงนี้กันกรณี JS ถูกปิด/ข้าม/ยิง POST ตรงมาเอง ไม่ใช่พึ่งแค่ JS ฝั่ง client
            if (Yii::$app->request->post('certify_data') !== '1' || Yii::$app->request->post('certify_true') !== '1') {
                $valid = false;
                Yii::$app->session->setFlash('error', 'กรุณายืนยันข้อความรับรองทั้ง 2 ข้อในหน้าตรวจสอบก่อนส่งรายงาน');
            }

            // ไฟล์ PDF แนบแยกรายข้อ 6.1/6.2 — คนละ input จาก attachments[] ด้านบน (ผูกกับ index
            // ของแต่ละแถว ไม่ใช่ระดับทั้งฉบับ) ดึงเป็น array คู่ index เดียวกับ $publications/$ipFilings
            // ไว้ก่อน จะได้ใช้ได้ทั้งตอน validate และตอน save
            $publicationFiles = [];
            foreach ($publications as $i => $pub) {
                $publicationFiles[$i] = UploadedFile::getInstanceByName("ReportPublication[$i][pdf_file]");
                if ($publicationFiles[$i] !== null) {
                    $valid = $this->validateOptionalPdf($publicationFiles[$i], 'ไฟล์แนบผลงานตีพิมพ์รายการที่ ' . ($i + 1), $attachmentErrors) && $valid;
                }
            }
            $ipFilingFiles = [];
            foreach ($ipFilings as $i => $ip) {
                $ipFilingFiles[$i] = UploadedFile::getInstanceByName("ReportIpFiling[$i][pdf_file]");
                if ($ipFilingFiles[$i] !== null) {
                    $valid = $this->validateOptionalPdf($ipFilingFiles[$i], 'ไฟล์แนบทรัพย์สินทางปัญญารายการที่ ' . ($i + 1), $attachmentErrors) && $valid;
                }
            }

            // ข้อ 6.1/6.2 เป็นสาขาของข้อ 6 — validate ก็ต่อเมื่อตอบ "มีการตีพิมพ์เผยแพร่" เท่านั้น
            // และข้ามแถวที่ผู้ใช้ไม่ได้กรอกอะไรเลย (isBlank) ไม่บังคับให้กรอกครบทุกแถว
            if ($model->has_publication === 'yes') {
                foreach ($publications as $pub) {
                    if (!$pub->isBlank()) {
                        $valid = $pub->validate() && $valid;
                    }
                }
                foreach ($ipFilings as $ip) {
                    if (!$ip->isBlank()) {
                        $valid = $ip->validate() && $valid;
                    }
                }
            }

            if ($valid) {
                $transaction = Yii::$app->db->beginTransaction();
                try {
                    if (!$model->save(false)) {
                        throw new \RuntimeException('บันทึกรายงานไม่สำเร็จ');
                    }

                    if ($model->has_publication === 'yes') {
                        foreach ($publications as $i => $pub) {
                            if ($pub->isBlank()) {
                                continue;
                            }
                            $pub->report_id = $model->id;
                            if (!$pub->save(false)) {
                                throw new \RuntimeException('บันทึกผลงานตีพิมพ์ไม่สำเร็จ');
                            }
                            if ($publicationFiles[$i] ?? null) {
                                $this->saveItemAttachment($publicationFiles[$i], $model->id, ['publication_id' => $pub->id]);
                            }
                        }
                        foreach ($ipFilings as $i => $ip) {
                            if ($ip->isBlank()) {
                                continue;
                            }
                            $ip->report_id = $model->id;
                            if (!$ip->save(false)) {
                                throw new \RuntimeException('บันทึกข้อมูลทรัพย์สินทางปัญญาไม่สำเร็จ');
                            }
                            if ($ipFilingFiles[$i] ?? null) {
                                $this->saveItemAttachment($ipFilingFiles[$i], $model->id, ['ip_filing_id' => $ip->id]);
                            }
                        }
                    }

                    if ($attachmentFiles) {
                        foreach ($attachmentFiles as $file) {
                            $this->saveItemAttachment($file, $model->id, []);
                        }
                    }

                    $transaction->commit();
                    Yii::$app->session->setFlash('success', 'บันทึกรายงานความก้าวหน้าเรียบร้อยแล้ว');
                    return $this->redirect(['my-reports']);
                } catch (\Throwable $e) {
                    $transaction->rollBack();
                    // DB rollback ไม่ย้อนไฟล์ที่เขียนลงดิสก์ไปแล้ว — ลบโฟลเดอร์ของรายงานที่ไม่ถูกบันทึกนี้ทิ้ง
                    // ไม่งั้นไฟล์ค้างเป็นขยะ และอาจไปปนกับ id เดียวกันที่ถูกใช้ซ้ำภายหลัง
                    if ($model->id) {
                        FileHelper::removeDirectory(Yii::getAlias('@app/uploads/reports/' . (int) $model->id));
                    }
                    // รหัสอ้างอิงให้ผู้ใช้แจ้งแอดมินได้ แล้วค้นสาเหตุจริงใน runtime/logs/app.log ด้วยรหัสนี้
                    // (ข้อความ exception อาจมี SQL/path ภายในจึงไม่แสดงให้ผู้ใช้ทั่วไป — แสดงเฉพาะแอดมิน)
                    $errorRef = date('ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
                    Yii::error(sprintf('[ref %s] oid=%s user=%s %s', $errorRef, $oid, Yii::$app->session->get('sso_email'), (string) $e), __METHOD__);
                    $message = 'เกิดข้อผิดพลาดขณะบันทึกรายงาน กรุณาลองใหม่อีกครั้ง (รหัสอ้างอิง ' . $errorRef . ')';
                    if (Admin::isEmailAdmin((string) Yii::$app->session->get('sso_email'))) {
                        $message .= ' — สาเหตุ (แสดงเฉพาะผู้ดูแลระบบ): ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300);
                    }
                    Yii::$app->session->setFlash('error', $message);
                }
            }
        }

        return $this->render('create', [
            'project' => $project,
            'model' => $model,
            'publications' => $publications,
            'ipFilings' => $ipFilings,
            'attachmentErrors' => $attachmentErrors,
        ]);
    }

    public function actionView($id)
    {
        $model = ProgressReport::findOne($id);
        if (!$model) {
            throw new NotFoundHttpException('ไม่พบรายงานนี้');
        }

        return $this->render('view', ['model' => $model, 'rows' => $this->buildReportRows($model)]);
    }

    /**
     * ส่งออกรายงานฉบับเดียวกับที่เห็นบน report/view เป็น PDF — เปิดให้ทุกคนที่เข้าดูหน้า report/view
     * ได้อยู่แล้ว ไม่ได้จำกัดเฉพาะ admin เหมือนหน้า export อื่น ๆ ในระบบ เพราะตัวหน้า report/view เอง
     * ก็ไม่ได้ gate ไว้เฉพาะ admin เช่นกัน
     */
    public function actionExportPdf($id)
    {
        $model = ProgressReport::findOne($id);
        if (!$model) {
            throw new NotFoundHttpException('ไม่พบรายงานนี้');
        }

        $html = $this->renderPartial('_view-export-pdf', [
            'model' => $model,
            'rows' => $this->buildReportRows($model),
        ]);

        $mpdf = PdfHelper::create();
        $mpdf->WriteHTML($html);
        $pdfContent = $mpdf->Output('', Destination::STRING_RETURN);

        return Yii::$app->response->sendContentAsFile(
            $pdfContent,
            "report-{$model->id}.pdf",
            ['mimeType' => 'application/pdf']
        );
    }

    /**
     * สร้าง array แถวข้อมูลรายงาน (ข้อ 1-6) แบบเดียวกับที่ report/view.php แสดง — แยกออกมาจากตัว view
     * เพื่อให้ actionExportPdf() เอาไปสร้าง PDF ด้วยข้อมูลชุดเดียวกันได้โดยไม่ต้องเขียน logic
     * เงื่อนไข (ข้อไหนต้องมีรายละเอียดเพิ่มเมื่อไหร่) ซ้ำอีกชุด
     */
    private function buildReportRows(ProgressReport $model): array
    {
        $statusLabels = [
            'not_started' => 'ยังไม่เริ่มดำเนินการ',
            'in_progress' => 'อยู่ระหว่างดำเนินการ',
            'completed' => 'ดำเนินการเสร็จสิ้น',
            'completed_closing' => 'ดำเนินการเสร็จสิ้นและขอแจ้งปิดโครงการ',
            'terminated_early' => 'ยุติโครงการก่อนกำหนด',
            'cancelled' => 'ยกเลิกโครงการ',
        ];
        $yesNoLabels = ['yes' => 'ใช่', 'no' => 'ไม่ใช่'];

        $rows = [
            'ข้อ 1: เลขที่โครงการ' => $model->project_code,
            'วันที่พิจารณา' => preg_replace('/^ครั้งที่\s*\S*\s*/u', '', (string) $model->meeting_ref),
            'ข้อ 2: ชื่อหัวหน้าโครงการ' => $model->pi_name,
            'ข้อ 3: ชื่อโครงการ (ภาษาไทย)' => $model->project_name_th,
            'ข้อ 4: ชื่อโครงการ (ภาษาอังกฤษ)' => $model->project_name_en,
            'มีการเปลี่ยนแปลงวัตถุประสงค์หรือไม่' => $model->objective_changed === 'changed' ? 'มีการเปลี่ยนแปลง' : 'เหมือนเดิม',
        ];
        if ($model->objective_changed === 'changed') {
            $rows['รายละเอียดการเปลี่ยนแปลงวัตถุประสงค์'] = $model->objective_change_detail;
        }
        $rows['ข้อ 2: สถานะการดำเนินโครงการ'] = $statusLabels[$model->status] ?? $model->status;
        if ($model->status === 'not_started') {
            $rows['วันที่คาดว่าจะเริ่มดำเนินการ'] = ThaiDate::format($model->expected_start_date, false);
        } elseif ($model->status === 'in_progress') {
            $rows['วันที่คาดว่าจะเสร็จสิ้น'] = ThaiDate::format($model->expected_complete_date, false);
        } elseif (in_array($model->status, ['completed', 'completed_closing'], true)) {
            $rows['วันที่ดำเนินการเสร็จสิ้น'] = ThaiDate::format($model->completed_date, false);
        }
        if (in_array($model->status, ['not_started', 'terminated_early', 'cancelled'], true)) {
            $rows['เหตุผลที่ยังไม่เริ่มดำเนินการ/ยุติ/ยกเลิกโครงการ'] = $model->stop_reason;
        }
        $rows['ข้อ 3.1: จำนวนสัตว์ที่ขอ/ได้รับอนุมัติ'] = sprintf(
            'ตัวผู้ %d ตัว, ตัวเมีย %d ตัว',
            $model->animal_requested_male,
            $model->animal_requested_female
        );
        if ($model->animal_requested_note) {
            $rows['หมายเหตุ (ข้อ 3.1)'] = $model->animal_requested_note;
        }
        $usedUnitLabel = ProgressReport::UNIT_LABELS[$model->animal_used_unit] ?? $model->animal_used_unit;
        $rows['ข้อ 3.2: จำนวนสัตว์ที่ใช้จริง'] = sprintf(
            'ตัวผู้ %d %s, ตัวเมีย %d %s',
            $model->animal_used_male,
            $usedUnitLabel,
            $model->animal_used_female,
            $usedUnitLabel
        );
        if ($model->animal_used_note) {
            $rows['หมายเหตุ (ข้อ 3.2)'] = $model->animal_used_note;
        }
        // เทียบ "จำนวนที่เหลือ" ได้เฉพาะตอนหน่วยเป็น "ตัว" เหมือนข้อ 3.1 — ถ้าหน่วยอื่น (มล./ล./กก.)
        // ตัวเลขคนละมิติกัน ลบกันไม่ได้
        if ($model->animal_used_unit === 'head') {
            $rows['จำนวนที่เหลือ (ตัวผู้ / ตัวเมีย)'] = sprintf(
                '%d / %d ตัว',
                $model->animal_requested_male - $model->animal_used_male,
                $model->animal_requested_female - $model->animal_used_female
            );
        }
        $rows['ข้อ 4.1: มีการเปลี่ยนแปลงวิธีการทดลองหรือไม่'] = $yesNoLabels[$model->method_changed] ?? $model->method_changed;
        if ($model->method_changed === 'yes') {
            $rows['รายละเอียดการเปลี่ยนแปลงวิธีการทดลอง'] = $model->method_change_detail;
        }
        $rows['ข้อ 4.2: การปฏิบัติต่อสัตว์หลังจากเสร็จสิ้นโครงการ'] =
            ProgressReport::POST_STUDY_HANDLING_LABELS[$model->post_study_handling] ?? $model->post_study_handling;
        if ($model->post_study_handling === 'changed') {
            $rows['รายละเอียดการเปลี่ยนแปลงวิธีปฏิบัติต่อสัตว์'] = $model->post_study_handling_detail;
        }
        $rows['ข้อ 4.3: มีเหตุการณ์ไม่พึงประสงค์เกิดขึ้นหรือไม่'] = $yesNoLabels[$model->adverse_event] ?? $model->adverse_event;
        if ($model->adverse_event === 'yes') {
            $rows['รายละเอียดเหตุการณ์ไม่พึงประสงค์'] = $model->adverse_event_detail;
        }
        $rows['ข้อ 4.4: มีการเปลี่ยนแปลงผู้ปฏิบัติงานหรือไม่'] = $yesNoLabels[$model->personnel_changed] ?? $model->personnel_changed;
        if ($model->personnel_changed === 'yes') {
            $rows['รายละเอียดการเปลี่ยนแปลงผู้ปฏิบัติงาน'] = $model->personnel_change_detail;
        }
        $rows['ข้อ 4.5: พบวิธีการทดแทนการใช้สัตว์ทดลองหรือไม่'] = $yesNoLabels[$model->alt_method_found] ?? $model->alt_method_found;
        if ($model->alt_method_found === 'yes') {
            $rows['รายละเอียดวิธีการทดแทน'] = $model->alt_method_detail;
        }
        $rows['ข้อ 5: สรุปผลการดำเนินงาน'] = $model->study_summary;
        $rows['ข้อ 6: การตีพิมพ์ เผยแพร่ หรือนำไปใช้ประโยชน์'] = $model->has_publication === 'yes'
            ? 'มีการตีพิมพ์เผยแพร่'
            : 'ไม่มีการตีพิมพ์เผยแพร่';
        $rows['ส่งรายงานโดย'] = $model->submitted_by_email;
        $rows['วันที่ส่งรายงาน'] = ThaiDate::format($model->created_at);

        return $rows;
    }

    /**
     * แอดมินกด "ตรวจแล้ว"/"ปฏิเสธ" ที่ report/view — ปฏิเสธต้องระบุเหตุผล (บังคับทั้งฝั่ง client
     * ใน view และ server ผ่าน rules() ของ ProgressReport) แล้วส่งอีเมลแจ้งผู้ส่งรายงานอัตโนมัติ
     */
    public function actionReviewDecision($id)
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException();
        }

        $model = ProgressReport::findOne($id);
        if (!$model) {
            throw new NotFoundHttpException('ไม่พบรายงานนี้');
        }

        if (!Admin::isEmailAdmin((string) Yii::$app->session->get('sso_email'))) {
            Yii::$app->session->setFlash('error', 'คุณไม่มีสิทธิ์ตรวจสอบรายงาน (สำหรับผู้ดูแลระบบเท่านั้น)');
            return $this->redirect(['view', 'id' => $model->id]);
        }

        $decision = Yii::$app->request->post('decision');
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new BadRequestHttpException();
        }

        $model->review_status = $decision;
        $model->rejection_reason = $decision === 'rejected'
            ? trim((string) Yii::$app->request->post('rejection_reason', ''))
            : null;

        if (!$model->validate(['review_status', 'rejection_reason'])) {
            Yii::$app->session->setFlash('error', 'กรุณาระบุเหตุผลก่อนปฏิเสธรายงาน');
            return $this->redirect(['view', 'id' => $model->id]);
        }

        $model->reviewed_at = date('Y-m-d H:i:s');
        $model->reviewed_by = (string) Yii::$app->session->get('sso_email');
        $model->save(false);

        if ($decision === 'rejected') {
            $notification = ReminderService::sendRejectionNotice(
                $model,
                $model->rejection_reason,
                (string) Yii::$app->session->get('sso_email')
            );
            Yii::$app->session->setFlash(
                $notification->sent_status === 'sent' ? 'success' : 'warning',
                $notification->sent_status === 'sent'
                    ? 'บันทึกการปฏิเสธ และส่งอีเมลแจ้งผู้ส่งรายงานเรียบร้อยแล้ว'
                    : 'บันทึกการปฏิเสธแล้ว แต่ส่งอีเมลแจ้งผู้ส่งรายงานไม่สำเร็จ'
            );
        } else {
            Yii::$app->session->setFlash('success', 'บันทึกผลตรวจสอบเรียบร้อยแล้ว');
        }

        return $this->redirect(['view', 'id' => $model->id]);
    }

    /**
     * แอดมินลบรายงานทั้งฉบับ (เช่น ข้อมูลที่ใช้ทดสอบ) — ลบแถว progress_reports ซึ่งตารางลูก
     * (ผลงานตีพิมพ์/ทรัพย์สินทางปัญญา/ไฟล์แนบ) ถูกลบตามด้วย ON DELETE CASCADE ใน DB แล้วลบโฟลเดอร์ไฟล์จริง
     * uploads/reports/{id} ตามหลัง (ลบถาวร กู้คืนไม่ได้) — ไม่แตะแถว research_projects
     */
    public function actionDelete($id)
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException();
        }

        if (!Admin::isEmailAdmin((string) Yii::$app->session->get('sso_email'))) {
            Yii::$app->session->setFlash('error', 'คุณไม่มีสิทธิ์ลบรายงาน (สำหรับผู้ดูแลระบบเท่านั้น)');
            return $this->redirect(['/report/my-reports']);
        }

        $model = ProgressReport::findOne($id);
        if (!$model) {
            throw new NotFoundHttpException('ไม่พบรายงานนี้');
        }

        $oid = $model->oid;
        $reportId = (int) $model->id;
        $model->delete();

        // ลบไฟล์หลัง DB สำเร็จ — ถ้าลบแถวไม่สำเร็จจะ throw ก่อนถึงตรงนี้ ไฟล์จึงไม่หายทั้งที่รายงานยังอยู่
        $dir = Yii::getAlias('@app/uploads/reports/' . $reportId);
        if (is_dir($dir)) {
            FileHelper::removeDirectory($dir);
        }

        Yii::info(sprintf('รายงาน id=%d (oid=%s) ถูกลบโดย %s', $reportId, $oid, Yii::$app->session->get('sso_email')), __METHOD__);
        Yii::$app->session->setFlash('success', 'ลบรายงานเรียบร้อยแล้ว');

        return $this->redirect(['oid', 'oid' => $oid]);
    }

    /**
     * แอดมินลบโครงการ — ลบได้เฉพาะโครงการที่ "ไม่มีรายงานเหลือแล้ว" เท่านั้น ถ้ายังมีต้องลบรายงานทีละฉบับก่อน
     * (actionDelete) เพราะ FK progress_reports.oid เป็น ON DELETE CASCADE การลบโครงการตรงๆ จะพารายงานหายไปด้วย
     * ประวัติการส่งอีเมลของโครงการยังถูกลบตาม cascade; ข้อมูลโครงการดึงใหม่จากต้นทางได้
     */
    public function actionDeleteProject($oid)
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException();
        }

        if (!Admin::isEmailAdmin((string) Yii::$app->session->get('sso_email'))) {
            Yii::$app->session->setFlash('error', 'คุณไม่มีสิทธิ์ลบโครงการ (สำหรับผู้ดูแลระบบเท่านั้น)');
            return $this->redirect(['/report/my-reports']);
        }

        $project = ResearchProject::findOne(['oid' => $oid]);
        if (!$project) {
            throw new NotFoundHttpException('ไม่พบโครงการนี้');
        }
        $oid = $project->oid;

        // ล็อกแถวโครงการก่อนนับรายงาน — กันมีคนส่งรายงานเข้ามาระหว่างนับกับลบ แล้วถูก cascade ลบไปด้วย
        $transaction = Yii::$app->db->beginTransaction();
        try {
            Yii::$app->db->createCommand('SELECT oid FROM research_projects WHERE oid = :oid FOR UPDATE', [':oid' => $oid])->queryScalar();
            $reportCount = (int) ProgressReport::find()->where(['oid' => $oid])->count();
            if ($reportCount === 0) {
                $project->delete();
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        if ($reportCount > 0) {
            Yii::$app->session->setFlash('error', sprintf(
                'ลบโครงการไม่ได้ เพราะยังมีรายงาน %d ฉบับ กรุณาลบรายงานทั้งหมดของโครงการก่อน',
                $reportCount
            ));
            return $this->redirect(['oid', 'oid' => $oid]);
        }

        Yii::warning(sprintf('โครงการ oid=%s ถูกลบโดย %s', $oid, Yii::$app->session->get('sso_email')), __METHOD__);
        Yii::$app->session->setFlash('success', sprintf('ลบโครงการ (oid %s) เรียบร้อยแล้ว', Html::encode($oid)));

        return $this->redirect(['index']);
    }

    public function actionDownloadAttachment($id)
    {
        $attachment = ReportAttachment::findOne($id);
        if (!$attachment || !is_file($attachment->getStoragePath())) {
            throw new NotFoundHttpException('ไม่พบไฟล์แนบนี้');
        }

        return Yii::$app->response->sendFile(
            $attachment->getStoragePath(),
            $attachment->original_filename,
            ['mimeType' => 'application/pdf']
        );
    }

    /**
     * ดึง/อัปเดตข้อมูลโครงการจากระบบ iacuc.kku.ac.th เข้า research_projects เฉยๆ โดยไม่ผ่านฟอร์มรายงาน — ใช้กรณี
     * โครงการได้รับอนุมัติแล้วแต่ยังไม่มีใครเปิดหน้า report/create เลยสักครั้ง (เช่น แอดมินอยากลงทะเบียน
     * โครงการไว้ล่วงหน้าเพื่อให้ค้นหา/ส่งอีเมลแจ้งเตือนได้ ทั้งที่ยังไม่มีรายงานความก้าวหน้าฉบับแรก)
     */
    public function actionFetch($oid)
    {
        $existedBefore = ResearchProject::find()->where(['oid' => $oid])->exists();

        $project = ProjectSourceService::fetchAndUpsert($oid);
        if (!$project) {
            Yii::$app->session->setFlash('error', 'ไม่พบโครงการนี้ หรือระบบต้นทางไม่ตอบสนอง กรุณาตรวจสอบรหัส oid อีกครั้ง');
            return $this->redirect(['index']);
        }

        Yii::$app->session->setFlash(
            'success',
            $existedBefore
                ? 'อัปเดตข้อมูลโครงการจากระบบ iacuc.kku.ac.th เรียบร้อยแล้ว'
                : 'ดึงข้อมูลโครงการใหม่เข้าระบบเรียบร้อยแล้ว (ยังไม่มีการบันทึกรายงานความก้าวหน้า — กด "ส่งรายงานฉบับใหม่" ได้เมื่อพร้อม)'
        );

        return $this->redirect(['oid', 'oid' => $project->oid]);
    }

    /** จำนวน oid สูงสุดต่อการดึงหนึ่งครั้ง — ดึงทีละโครงการ (timeout ต้นทาง 8 วินาที/โครงการ) กันหน้าค้างนานเกินไป */
    private const FETCH_MANY_LIMIT = 30;

    /**
     * ดึงโครงการจาก iacuc.kku.ac.th เข้าระบบ "หลายโครงการพร้อมกัน" — รับรายการ oid จาก textarea (คั่นด้วย
     * ขึ้นบรรทัดใหม่ จุลภาค เซมิโคลอน หรือเว้นวรรค) ทำทีละตัวแล้วสรุปผลรวม: ใหม่/อัปเดต/ล้มเหลว
     * (ล้มเหลวตัวหนึ่งไม่หยุดตัวอื่น) เฉพาะแอดมิน เพราะเรียกต้นทางหลายครั้ง
     *
     * เรียกได้ 2 ทาง: ฟอร์มหน้ารายการโครงการ (POST) และลิงก์ที่ระบบอื่นแสดงให้แอดมินกด (GET)
     * ?r=report/fetch-many&oids=123,124,125 — ยังไม่ล็อกอินก็กดได้ SecureController จะพาไปล็อกอินแล้วกลับมาที่
     * ลิงก์เดิม; GET ยอมรับได้เพราะผลคือการดึง/อัปเดตข้อมูลจากต้นทางเท่านั้น (ไม่ลบ/ไม่แก้ด้วยค่าจากลิงก์)
     */
    public function actionFetchMany()
    {
        if (!Admin::isEmailAdmin((string) Yii::$app->session->get('sso_email'))) {
            Yii::$app->session->setFlash('error', 'คุณไม่มีสิทธิ์เพิ่มโครงการ (สำหรับผู้ดูแลระบบเท่านั้น)');
            return $this->redirect(['/report/my-reports']);
        }

        $request = Yii::$app->request;
        $raw = $request->isPost ? $request->post('oids', '') : $request->get('oids', '');
        // กัน ?oids[]=... (ได้ array มาแทนข้อความ) ไม่ให้กลายเป็น error 500
        $raw = is_string($raw) ? $raw : '';
        $tokens = preg_split('/[\s,;]+/u', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // ตัดตัวซ้ำโดยคงลำดับเดิม
        $tokens = array_values(array_unique($tokens));

        if (!$tokens) {
            Yii::$app->session->setFlash('error', 'กรุณากรอกรหัส oid อย่างน้อย 1 รายการ');
            return $this->redirect(['index']);
        }
        if (count($tokens) > self::FETCH_MANY_LIMIT) {
            Yii::$app->session->setFlash('error', sprintf(
                'กรอก oid ได้ไม่เกิน %d รายการต่อครั้ง (กรอกมา %d รายการ) — ไม่มีการดึงข้อมูลใดๆ กรุณาแบ่งเป็นหลายครั้ง',
                self::FETCH_MANY_LIMIT,
                count($tokens)
            ));
            return $this->redirect(['index']);
        }

        // โครงการละไม่เกิน 8 วินาที (timeout ของ curl) x จำนวนสูงสุด — เผื่อเวลา ไม่ให้ PHP ตัดกลางทาง
        @set_time_limit(60 + self::FETCH_MANY_LIMIT * 10);

        $added = [];
        $updated = [];
        $failed = [];
        foreach ($tokens as $oid) {
            // oid ถูกต่อเข้า path ของ URL ต้นทาง — รับเฉพาะรูปแบบที่ปลอดภัย (คอลัมน์ oid ยาวไม่เกิน 20)
            if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', $oid)) {
                $failed[] = $oid . ' (รูปแบบไม่ถูกต้อง)';
                continue;
            }

            $existedBefore = ResearchProject::find()->where(['oid' => $oid])->exists();
            try {
                $project = ProjectSourceService::fetchAndUpsert($oid);
            } catch (\Throwable $e) {
                Yii::error((string) $e, __METHOD__);
                $project = null;
            }

            if (!$project) {
                $failed[] = $oid . ' (ไม่พบโครงการ หรือระบบต้นทางไม่ตอบสนอง)';
            } elseif ($existedBefore) {
                $updated[] = $oid;
            } else {
                $added[] = $oid;
            }
        }

        $flash = Yii::$app->session;
        $enc = static fn (array $list): string => implode(', ', array_map([Html::class, 'encode'], $list));
        if ($added) {
            $flash->addFlash('success', sprintf('ดึงข้อมูลโครงการใหม่เข้าระบบแล้ว %d โครงการ: %s', count($added), $enc($added)));
        }
        if ($updated) {
            $flash->addFlash('info', sprintf('โครงการที่มีอยู่แล้ว อัปเดตข้อมูลจากต้นทางแล้ว %d โครงการ: %s', count($updated), $enc($updated)));
        }
        if ($failed) {
            $flash->addFlash('error', sprintf('ดึงข้อมูลไม่สำเร็จ %d รายการ: %s — ตรวจสอบรหัส oid แล้วลองใหม่เฉพาะรายการนี้', count($failed), $enc($failed)));
        }

        // โครงการเดียวที่ดึงสำเร็จ → ไปหน้าประวัติของโครงการนั้นเหมือนการดึงทีละตัวเดิม
        if (count($tokens) === 1 && ($added || $updated)) {
            return $this->redirect(['oid', 'oid' => ($added ?: $updated)[0]]);
        }

        return $this->redirect(['index']);
    }

    public function actionOid($oid)
    {
        $project = ResearchProject::findOne(['oid' => $oid]);
        if (!$project) {
            throw new NotFoundHttpException(
                'ยังไม่เคยดึงข้อมูลโครงการนี้ กรุณาเปิดผ่านลิงก์ "แจ้งความก้าวหน้าโครงการ" ก่อน'
            );
        }

        $reportsProvider = new ActiveDataProvider([
            'query' => ProgressReport::find()
                ->where(['oid' => $oid])
                ->orderBy(['created_at' => SORT_DESC]),
            'pagination' => [
                'pageSize' => 25,
            ],
            'sort' => false,
        ]);

        // บันทึกการส่งอีเมล (reminder/ปฏิเสธรายงาน/ประกาศ) ของโครงการนี้ — pageParam แยกจาก
        // reportsProvider ด้านบน กันไม่ให้เลขหน้าชนกันเวลาทั้งสองตารางอยู่ในหน้าเดียวกัน
        $notificationsProvider = new ActiveDataProvider([
            'query' => ReportNotification::find()
                ->where(['oid' => $oid])
                ->orderBy(['sent_at' => SORT_DESC]),
            'pagination' => [
                'pageParam' => 'notif-page',
                'pageSize' => 25,
            ],
            'sort' => false,
        ]);

        return $this->render('oid', [
            'project' => $project,
            'reports' => $reportsProvider->getModels(),
            'reportsProvider' => $reportsProvider,
            'notifications' => $notificationsProvider->getModels(),
            'notificationsProvider' => $notificationsProvider,
        ]);
    }

    /**
     * สร้าง array ของ sub-model (ReportPublication/ReportIpFiling) จากข้อมูล POST ที่ผูก index
     * ไว้แล้ว เช่น ReportPublication[0][article_title] — โหลดด้วย formName ว่างเพราะ POST
     * ถูก key ด้วย index อยู่แล้ว ไม่ต้องเผื่อ prefix ชื่อ model ซ้ำอีกชั้น
     *
     * @return ReportPublication[]|ReportIpFiling[]
     */
    private function buildSubModels(string $class, array $postData): array
    {
        if (empty($postData)) {
            return [new $class()];
        }

        $models = [];
        foreach ($postData as $attributes) {
            $instance = new $class();
            $instance->load((array) $attributes, '');
            $models[] = $instance;
        }

        return $models;
    }

    /**
     * ตรวจไฟล์ PDF แนบรายข้อ (ข้อ 6.1/6.2) ด้วย FileValidator เดียวกับที่ใช้กับ attachments[]
     * ระดับทั้งฉบับ — คนละ error bucket กัน ($errors อ้างอิงแบบ by-reference ต่อท้ายเข้า
     * $attachmentErrors ของผู้เรียก) ใส่ label นำหน้าบอกว่าไฟล์นี้เป็นของรายการไหน กันสับสนตอนแสดงผล
     * รวมกับ error ของ attachments[] ในช่องเดียวกัน
     */
    private function validateOptionalPdf(UploadedFile $file, string $label, array &$errors): bool
    {
        $model = new DynamicModel(['file' => $file]);
        $model->addRule('file', 'file', self::pdfFileRule());

        if ($model->validate()) {
            return true;
        }

        foreach ($model->getErrors('file') as $error) {
            $errors[] = "{$label}: {$error}";
        }

        return false;
    }

    /**
     * บันทึกไฟล์แนบ (PDF) ลงดิสก์ + สร้างแถว report_attachments — ใช้ร่วมกันทั้งเอกสารแนบระดับทั้งฉบับ
     * (attachments[] เดิม, $extraAttrs ว่าง) และไฟล์แนบรายข้อ 6.1/6.2 ($extraAttrs มี publication_id
     * หรือ ip_filing_id) เก็บไฟล์จริงไว้ที่โฟลเดอร์เดียวกันตาม report_id เสมอไม่ว่าจะผูกกับรายการย่อย
     * หรือไม่ (ดาวน์โหลดผ่าน ReportController::actionDownloadAttachment() เส้นทางเดียวกันหมด)
     */
    private function saveItemAttachment(UploadedFile $file, int $reportId, array $extraAttrs): void
    {
        $dir = Yii::getAlias('@app/uploads/reports/' . $reportId);
        FileHelper::createDirectory($dir, 0775);

        $storedFilename = Yii::$app->security->generateRandomString() . '.pdf';
        if (!$file->saveAs($dir . '/' . $storedFilename)) {
            throw new \RuntimeException('บันทึกไฟล์แนบไม่สำเร็จ');
        }

        $attachment = new ReportAttachment(array_merge([
            'report_id' => $reportId,
            'original_filename' => $file->name,
            'stored_filename' => $storedFilename,
            'file_size' => $file->size,
        ], $extraAttrs));
        if (!$attachment->save()) {
            throw new \RuntimeException('บันทึกข้อมูลไฟล์แนบไม่สำเร็จ');
        }
    }
}
