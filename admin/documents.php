<?php
// admin/documents.php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$admin = require_admin();
$pdo = get_db();

$uploadDir = __DIR__ . '/../uploads/documents/';
if (!is_dir($uploadDir)) { mkdir($uploadDir, 0755, true); }

// Archive support: make sure the documents table has the "archived_at" column.
// It is added automatically the first time this page loads (NULL = not archived).
try {
    $col = $pdo->query("SHOW COLUMNS FROM documents LIKE 'archived_at'")->fetch();
    if (!$col) { $pdo->exec("ALTER TABLE documents ADD COLUMN archived_at DATETIME NULL DEFAULT NULL"); }
} catch (PDOException $e) { /* ignore: column may already exist */ }

// 1. Fetch Categories for the Pill Navigation and Upload Form
try {
    $catStmt = $pdo->query("SELECT * FROM categories ORDER BY id ASC");
    $db_categories = $catStmt->fetchAll();
    $categories_map = [];
    foreach ($db_categories as $c) { $categories_map[$c['id']] = $c['name']; }
} catch (PDOException $e) { 
    $db_categories = []; $categories_map = [];
}

// Map specific icons to categories for the filter pills
function getCategoryUI($catName) {
    $name = strtolower($catName);
    if (strpos($name, 'information technology') !== false || strpos($name, 'bsit') !== false) {
        return ['icon' => '<path d="M2 3h20v14H2z"/><path d="M8 21h8"/><path d="M12 17v4"/>'];
    } elseif (strpos($name, 'computer science') !== false || strpos($name, 'bscs') !== false) {
        return ['icon' => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>'];
    } elseif (strpos($name, 'business') !== false || strpos($name, 'bsba') !== false) {
        return ['icon' => '<rect x="2" y="7" width="20" height="14" rx="2" ry="2"/><path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"/>'];
    } elseif (strpos($name, 'accountancy') !== false || strpos($name, 'bsa') !== false) {
        return ['icon' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/>'];
    } elseif (strpos($name, 'hospitality') !== false || strpos($name, 'bshm') !== false) {
        return ['icon' => '<path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2v0a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"/>'];
    }
    return ['icon' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>'];
}

// 2. Handle Form Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Handle Upload Action
    if ($action === 'upload') {
        $title = trim($_POST['title'] ?? '');
        $authors = trim($_POST['authors'] ?? '');
        $keywords = trim($_POST['keywords'] ?? ''); 
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $pubYear = (int)($_POST['pub_year'] ?? date('Y'));
        $abstract = trim($_POST['abstract'] ?? '');
        $status = $_POST['status'] ?? 'draft';

        if (isset($_FILES['document_file']) && $_FILES['document_file']['error'] === UPLOAD_ERR_OK) {
            $tmpName = $_FILES['document_file']['tmp_name'];
            $fileName = basename($_FILES['document_file']['name']);
            $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            
            if ($ext === 'pdf') {
                $uniqueName = 'doc_' . time() . '_' . uniqid() . '.pdf';
                $destination = $uploadDir . $uniqueName;

                if (move_uploaded_file($tmpName, $destination)) {
                    $stmt = $pdo->prepare("INSERT INTO documents (title, abstract, authors, category_id, pub_year, file_path, status, uploaded_by, keywords) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$title, $abstract, $authors, $categoryId, $pubYear, $uniqueName, $status, $admin['id'], $keywords]);
                    flash_set('success', 'Document successfully uploaded and saved to the repository.');
                } else { flash_set('error', 'Failed to move the uploaded file. Check folder permissions.'); }
            } else { flash_set('error', 'Invalid file format. Only PDF files are allowed.'); }
        } else { flash_set('error', 'Please attach a valid PDF document.'); }
        
        header('Location: documents.php');
        exit;
    }

    // Handle Edit Action (Inline Modal)
    if ($action === 'edit') {
        $docId = (int)($_POST['doc_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $authors = trim($_POST['authors'] ?? '');
        $keywords = trim($_POST['keywords'] ?? ''); 
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $pubYear = (int)($_POST['pub_year'] ?? date('Y'));
        $abstract = trim($_POST['abstract'] ?? '');

        if ($docId > 0 && !empty($title)) {
            $stmt = $pdo->prepare("UPDATE documents SET title=?, abstract=?, authors=?, category_id=?, pub_year=?, keywords=? WHERE id=?");
            $stmt->execute([$title, $abstract, $authors, $categoryId, $pubYear, $keywords, $docId]);
            flash_set('success', 'Document details successfully updated.');
        } else {
            flash_set('error', 'Failed to update document. Required fields missing.');
        }
        
        header('Location: documents.php');
        exit;
    }

    $docId = (int)($_POST['doc_id'] ?? 0);

    // Handle Delete Action -> moves the document to the Archive (the PDF file is kept).
    // It is also set to "draft" so it is hidden from every public/student page.
    if ($action === 'archive') {
        $stmt = $pdo->prepare("UPDATE documents SET archived_at = NOW(), status = 'draft' WHERE id = ? AND archived_at IS NULL");
        $stmt->execute([$docId]);
        flash_set('success', "Document deleted and moved to the Archive.");
        header('Location: documents.php');
        exit;
    }

    // Handle Restore Action (Archive -> repository, comes back as a draft)
    if ($action === 'restore') {
        $stmt = $pdo->prepare("UPDATE documents SET archived_at = NULL, status = 'draft' WHERE id = ?");
        $stmt->execute([$docId]);
        flash_set('success', "Document restored from the Archive. It is now a draft, so publish it when ready.");
        header('Location: documents.php?view=archive');
        exit;
    }

    // Handle Permanent Delete Action (only from the Archive: removes the record and the PDF file)
    if ($action === 'delete_permanent') {
        $stmt = $pdo->prepare("SELECT file_path FROM documents WHERE id = ? AND archived_at IS NOT NULL");
        $stmt->execute([$docId]);
        $doc = $stmt->fetch();
        if ($doc) {
            if (!empty($doc['file_path'])) {
                $filePath = $uploadDir . $doc['file_path'];
                if (file_exists($filePath)) { unlink($filePath); }
            }
            $stmt = $pdo->prepare("DELETE FROM documents WHERE id = ?");
            $stmt->execute([$docId]);
            flash_set('success', "Document permanently deleted from the Archive.");
        } else {
            flash_set('error', "Document not found in the Archive.");
        }
        header('Location: documents.php?view=archive');
        exit;
    }

    // Handle Toggle Status Action
    if ($action === 'toggle_status') {
        $currentStatus = $_POST['current_status'];
        $newStatus = ($currentStatus === 'published') ? 'draft' : 'published';
        $stmt = $pdo->prepare("UPDATE documents SET status = ? WHERE id = ? AND archived_at IS NULL");
        $stmt->execute([$newStatus, $docId]);
        if ($currentStatus === 'pending') {
            flash_set('success', "Student submission approved and published.");
        } else {
            flash_set('success', "Document status updated to {$newStatus}.");
        }
        header('Location: documents.php');
        exit;
    }
}

// 3. Build Dynamic Search and Filter Query
$isArchive = (($_GET['view'] ?? '') === 'archive');
$activeCat = $_GET['cat'] ?? 'all';
$search = $_GET['search'] ?? '';
$status = $_GET['status'] ?? 'published'; // default filter: Published (choose "Status: All" to see everything)
$sort = $_GET['sort'] ?? 'newest';

// Normal view shows only documents that are not archived; Archive view shows only archived ones
$where = $isArchive ? " AND d.archived_at IS NOT NULL" : " AND d.archived_at IS NULL";
$params = [];

if ($activeCat !== 'all') { $where .= " AND d.category_id = ?"; $params[] = $activeCat; }
if (!empty($search)) { $where .= " AND (d.title LIKE ? OR d.abstract LIKE ?)"; $params[] = "%{$search}%"; $params[] = "%{$search}%"; }
if ($status !== 'all' && !$isArchive) { $where .= " AND d.status = ?"; $params[] = $status; }

// How many documents are sitting in the Archive (shown on the Archive button)
$archiveCount = (int)$pdo->query("SELECT COUNT(*) FROM documents WHERE archived_at IS NOT NULL")->fetchColumn();

// Pagination: the page does not scroll, so rows are split into pages.
// Change this number if you want more/fewer rows on one screen.
$perPage = 8;
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM documents d WHERE 1=1" . $where);
$countStmt->execute($params);
$totalDocs = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalDocs / $perPage));
$page = max(1, min((int)($_GET['page'] ?? 1), $totalPages));
$offset = ($page - 1) * $perPage;
$showFrom = $totalDocs > 0 ? $offset + 1 : 0;
$showTo = min($offset + $perPage, $totalDocs);

$query = "SELECT d.*, u.first_name, u.last_name FROM documents d LEFT JOIN users u ON d.uploaded_by = u.id WHERE 1=1" . $where;

$dateCol = $isArchive ? 'd.archived_at' : 'd.created_at';
if ($sort === 'oldest') { $query .= " ORDER BY {$dateCol} ASC"; }
elseif ($sort === 'title_asc') { $query .= " ORDER BY d.title ASC"; }
elseif ($isArchive) { $query .= " ORDER BY d.archived_at DESC"; }
else { $query .= " ORDER BY CASE WHEN d.status = 'pending' THEN 1 ELSE 2 END, d.created_at DESC"; }

$query .= " LIMIT {$perPage} OFFSET {$offset}";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$documents = $stmt->fetchAll();

// Build a link to another page while keeping the current search / filters / sort
function page_url($p) {
    $q = $_GET;
    $q['page'] = $p;
    return 'documents.php?' . http_build_query($q);
}

$success = flash_get('success');
$error = flash_get('error');
$currentYear = date('Y');
$years = range($currentYear + 1, 2010);
$viewParam = $isArchive ? '&view=archive' : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isArchive ? 'Archive' : 'Documents' ?> · ScholArchive Admin</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --sidebar-bg: #1900a6; 
            --sidebar-hover: #2100d4; 
            --bg-light: #f8f9fc;
            --white: #ffffff; 
            --text-dark: #1e293b; 
            --text-muted: #64748b;
            --primary: #1900a6; 
            --primary-hover: #100075; 
            --primary-light: #e0e7ff; 
            --danger: #ef4444; 
            --success: #10b981; 
            --border-light: #e2e8f0; 
            --font-family: 'Inter', sans-serif;
            --table-header: #1900a6;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        
        html, body { height: 100%; }
        body { 
            font-family: var(--font-family); 
            background-color: var(--bg-light); 
            color: var(--text-dark); 
            display: flex; 
            height: 100vh; 
            overflow: hidden; 
            background-image: radial-gradient(at 100% 0%, rgba(25, 0, 166, 0.05) 0px, transparent 40%),
                              radial-gradient(at 0% 100%, rgba(25, 0, 166, 0.03) 0px, transparent 40%);
            background-attachment: fixed;
        }

        /* Flush Sidebar */
        .sidebar { 
            width: 280px; 
            background: linear-gradient(180deg, var(--sidebar-bg) 0%, #0a0045 100%); 
            color: var(--white); 
            display: flex; 
            flex-direction: column; 
            flex-shrink: 0; 
            z-index: 10; 
            box-shadow: 4px 0 15px rgba(25, 0, 166, 0.1);
            height: 100vh;
            position: relative;
            overflow: hidden;
        }
        .sidebar::before {
            content: ''; position: absolute; bottom: -50px; left: -50px; width: 300px; height: 300px;
            border-radius: 50%; border: 40px solid rgba(255,255,255,0.05); pointer-events: none;
        }
        .sidebar::after {
            content: ''; position: absolute; bottom: -100px; right: -50px; width: 250px; height: 250px;
            border-radius: 50%; border: 30px solid rgba(255,255,255,0.03); pointer-events: none;
        }

        .brand { padding: 1.5rem; display: flex; align-items: center; justify-content: center; gap: 12px; font-weight: 800; font-size: 1.15rem; letter-spacing: 0.5px; position: relative; z-index: 2; border-bottom: 1px solid rgba(255,255,255,0.08); }
        .brand img { width: 32px; height: 32px; border-radius: 50%; object-fit: contain; background: #fff; padding: 2px; }
        
        .user-profile { margin: 1rem; background: rgba(255,255,255,0.08); border-radius: 12px; padding: 1rem; display: flex; align-items: center; gap: 12px; position: relative; z-index: 2; border: 1px solid rgba(255,255,255,0.1);}
        .avatar { width: 40px; height: 40px; background-color: #3b82f6; color: var(--white); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 1rem; position: relative; }
        .user-info h4 { font-size: 0.85rem; margin-bottom: 2px; font-weight: 600;}
        .user-info span { font-size: 0.7rem; color: rgba(255,255,255,0.7); }
        
        .nav-links { flex: 1; padding: 0 1rem; list-style: none; overflow-y: auto; position: relative; z-index: 2;}
        .nav-links li { margin-bottom: 0.25rem; }
        .nav-links a { display: flex; align-items: center; gap: 12px; padding: 0.85rem 1rem; color: rgba(255,255,255,0.8); text-decoration: none; border-radius: 10px; font-size: 0.85rem; font-weight: 500; transition: all 0.2s; }
        .nav-links a:hover, .nav-links a.active { background-color: rgba(255,255,255,0.15); color: var(--white); }
        
        .logout-wrap { padding: 1.25rem; position: relative; z-index: 2; border-top: 1px solid rgba(255,255,255,0.08); }
        .btn-logout { display: flex; align-items: center; justify-content: flex-start; gap: 10px; width: 100%; background: transparent; color: var(--white); padding: 0.85rem 1rem; border-radius: 10px; text-decoration: none; font-weight: 500; font-size: 0.85rem; transition: all 0.2s; }
        .btn-logout:hover { background: rgba(255,255,255,0.15); }

        /* Main Workspace — NO SCROLLING: everything fits in one screen, pages are changed with the numbers */
        .main-content { flex: 1; min-height: 0; min-width: 0; padding: 1.75rem 3rem; overflow: hidden; display: flex; flex-direction: column; }
        
        .header-top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; flex-shrink: 0; }
        .page-titles h1 { font-size: 1.8rem; font-weight: 800; color: var(--text-dark); margin-bottom: 0.4rem; letter-spacing: -0.5px; }
        .page-titles p { color: var(--text-muted); font-size: 0.95rem; }
        .header-actions { display: flex; align-items: center; gap: 10px; }

        .btn-primary { background: var(--primary); color: white; padding: 0.8rem 1.5rem; border-radius: 10px; border: none; font-size: 0.9rem; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s; cursor: pointer; font-family: inherit; text-decoration: none;}
        .btn-primary:hover { background: var(--primary-hover); transform: translateY(-1px); }

        /* Archive button (outlined) + count badge */
        .btn-secondary { background: var(--white); color: var(--text-dark); padding: 0.8rem 1.25rem; border-radius: 10px; border: 1px solid var(--border-light); font-size: 0.9rem; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; transition: all 0.2s; cursor: pointer; text-decoration: none; font-family: inherit; }
        .btn-secondary:hover { border-color: #cbd5e1; background: #f8fafc; }
        .count-badge { background: var(--primary-light); color: var(--primary); min-width: 22px; height: 22px; padding: 0 7px; border-radius: 11px; font-size: 0.72rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; }

        .alert { padding: 0.9rem 1.25rem; border-radius: 12px; font-size: 0.9rem; font-weight: 600; margin-bottom: 1rem; display: flex; align-items: center; gap: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); flex-shrink: 0; }
        .alert-success { background: rgba(255,255,255,0.9); backdrop-filter: blur(10px); color: #065f46; border-left: 4px solid #10b981; }
        .alert-error { background: rgba(255,255,255,0.9); backdrop-filter: blur(10px); color: #991b1b; border-left: 4px solid #ef4444; }

        /* Full Width Search & Filter Card */
        .filter-card { background: var(--white); border-radius: 12px; border: 1px solid var(--border-light); padding: 1rem 1.25rem; margin-bottom: 1.25rem; box-shadow: 0 4px 6px rgba(0,0,0,0.02); display: flex; flex-direction: column; gap: 1rem; flex-shrink: 0;}
        
        /* Category Pills + Search in one inline row */
        .filter-primary-row { display: flex; gap: 1.25rem; align-items: center; width: 100%; flex-wrap: wrap; }
        
        .category-pills { display: flex; gap: 8px; overflow-x: auto; scrollbar-width: none; margin: 0; flex-shrink: 0; }
        .category-pills::-webkit-scrollbar { display: none; }
        .cat-pill { display: inline-flex; align-items: center; gap: 8px; padding: 8px 16px; border-radius: 24px; border: 1px solid var(--border-light); background: var(--white); color: var(--text-muted); text-decoration: none; font-size: 0.8rem; font-weight: 600; white-space: nowrap; transition: all 0.2s; box-shadow: 0 2px 4px rgba(0,0,0,0.02); }
        .cat-pill svg { width: 14px; height: 14px; }
        .cat-pill:hover { border-color: var(--primary-light); color: var(--primary); background: #f8fafc; }
        .cat-pill.active { background: var(--primary); color: var(--white); border-color: var(--primary); box-shadow: 0 4px 10px rgba(25, 0, 166, 0.25); }

        .search-row { position: relative; flex: 1; min-width: 250px; }
        .search-icon { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #94a3b8; width: 18px; height: 18px;}
        .search-input { width: 100%; padding: 0.75rem 1rem 0.75rem 2.75rem; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 0.9rem; outline: none; transition: all 0.2s; color: var(--text-dark); background: #f8fafc; font-family: inherit;}
        .search-input:focus { border-color: var(--primary); box-shadow: 0 0 0 3px var(--primary-light); background: var(--white); }
        
        .controls-row { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; border-top: 1px solid var(--border-light); padding-top: 0.75rem; }
        .filters-group { display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; }
        .filter-select { padding: 0.5rem 2rem 0.5rem 1rem; border: none; font-size: 0.85rem; font-weight: 600; color: var(--text-dark); background-color: transparent; cursor: pointer; appearance: none; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right center; outline: none; font-family: inherit;}
        .btn-add-filter { display: inline-flex; align-items: center; gap: 6px; color: var(--primary); font-size: 0.85rem; font-weight: 600; text-decoration: none; transition: opacity 0.2s; }
        .btn-add-filter:hover { opacity: 0.8; }
        
        .sort-group { display: flex; align-items: center; gap: 0.5rem; font-size: 0.85rem; color: var(--text-muted); font-weight: 500; }
        .sort-group .filter-select { padding-left: 0.5rem; color: var(--text-dark); font-weight: 700; }

        /* Table Card Container (no vertical scrolling) */
        .table-card { background: var(--white); border-radius: 14px; border: 1px solid var(--border-light); box-shadow: 0 2px 10px rgba(0,0,0,0.02); overflow: hidden; display: flex; flex-direction: column; flex: 1; min-height: 0;}
        .table-scroll-wrap { width: 100%; overflow-y: hidden; overflow-x: auto; flex: 1; min-height: 0; display: flex; flex-direction: column; } 
        table { width: 100%; height: 100%; flex: 1 1 auto; border-collapse: collapse; text-align: left; min-width: 900px; }
        thead tr { height: 1px; }
        .row-empty td { border-bottom: none; pointer-events: none; background: transparent !important; }
        
        /* Table Header (text only) */
        th { background: var(--table-header); color: var(--white); padding: 0.95rem 1.75rem; font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.6px; font-weight: 700; border: none; white-space: nowrap;}
        
        td { padding: 0.5rem 1.75rem; border-bottom: 1px solid #eef1f6; font-size: 0.9rem; vertical-align: middle; transition: background 0.2s; }
        tr:hover td { background: #fafbfe; }
        tr:last-child td { border-bottom: none; }

        /* Pending documents: soft highlight */
        .row-pending td { background: #fffdf5; }
        .row-pending:hover td { background: #fffaeb; }

        /* Document title cell (no icons, just text) */
        .doc-title-wrap { display: flex; flex-direction: column; gap: 3px; min-width: 0; }
        .doc-title { display: block; max-width: 560px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-weight: 700; color: var(--text-dark); font-size: 0.95rem; line-height: 1.35; text-decoration: none;}
        .doc-title:hover { color: var(--primary); }
        .doc-meta { font-size: 0.78rem; color: var(--text-muted); font-weight: 500; }

        .cat-text { font-size: 0.85rem; font-weight: 600; color: var(--text-dark); white-space: nowrap; }

        /* Status Pill */
        .status-pill { display: inline-flex; align-items: center; justify-content: center; padding: 5px 12px; border-radius: 20px; font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; }
        .status-published { background: #dcfce7; color: #16a34a; }
        .status-draft { background: #f1f5f9; color: #475569; }
        .status-pending { background: #ffedd5; color: #c2410c; }
        .status-archived { background: #fee2e2; color: #b91c1c; }

        .date-text { color: var(--text-muted); font-size: 0.85rem; font-weight: 500; white-space: nowrap; }

        /* Action buttons (words, styled as real buttons) */
        .actions-cell { text-align: right; }
        .action-bar { display: flex; align-items: center; justify-content: flex-end; gap: 6px; }
        .action-bar form { margin: 0; }
        .act { font-family: inherit; font-size: 0.8rem; font-weight: 600; padding: 7px 14px; border-radius: 8px; border: 1px solid transparent; cursor: pointer; transition: all 0.2s; white-space: nowrap; }
        .act-edit { background: #e0e7ff; color: #3730a3; border-color: #c7d2fe; }
        .act-edit:hover { background: var(--primary); color: #fff; border-color: var(--primary); }
        .act-publish, .act-restore { background: #dcfce7; color: #15803d; border-color: #bbf7d0; }
        .act-publish:hover, .act-restore:hover { background: #16a34a; color: #fff; border-color: #16a34a; }
        .act-draft { background: #ffedd5; color: #c2410c; border-color: #fed7aa; }
        .act-draft:hover { background: #ea580c; color: #fff; border-color: #ea580c; }
        .act-delete { background: #fee2e2; color: #b91c1c; border-color: #fecaca; }
        .act-delete:hover { background: #dc2626; color: #fff; border-color: #dc2626; }

        .empty-state { text-align: center; padding: 3rem 2rem; color: var(--text-muted); }
        .empty-state h3 { font-size: 1.2rem; color: var(--text-dark); margin: 0.5rem 0; font-weight: 800; }

        /* PAGINATION (always pinned at the bottom of the card) */
        .pagination-bar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; padding: 0.85rem 1.75rem; border-top: 1px solid var(--border-light); background: #fbfbfe; flex-shrink: 0; }
        .pagination-info { font-size: 0.85rem; color: var(--text-muted); font-weight: 500; }
        .pagination-info strong { color: var(--text-dark); font-weight: 700; }
        .pagination { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .page-link { min-width: 38px; height: 38px; padding: 0 12px; display: inline-flex; align-items: center; justify-content: center; gap: 6px; border-radius: 10px; border: 1px solid var(--border-light); background: var(--white); color: var(--text-dark); text-decoration: none; font-size: 0.85rem; font-weight: 600; transition: all 0.2s; }
        .page-link svg { width: 14px; height: 14px; }
        .page-link:hover { border-color: var(--primary-light); color: var(--primary); background: #f1f0ff; }
        .page-link.current { background: var(--primary); border-color: var(--primary); color: var(--white); pointer-events: none; }
        .page-link.disabled { opacity: 0.45; pointer-events: none; background: #f1f5f9; }
        .page-ellipsis { min-width: 28px; text-align: center; color: var(--text-muted); font-weight: 700; }
        @media (max-width: 700px) { .pagination-bar { justify-content: center; } }

        /* UPLOAD & EDIT MODALS OVERLAY */
        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); z-index: 1000; display: none; align-items: center; justify-content: center; padding: 1rem; }
        .modal-overlay.active { display: flex; }
        .modal-card { background: var(--white); width: 100%; max-width: 750px; border-radius: 16px; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.1); display: flex; flex-direction: column; max-height: 90vh; overflow: hidden; }
        .modal-header { padding: 1.5rem 2rem; border-bottom: 1px solid var(--border-light); display: flex; justify-content: space-between; align-items: center; background: #f8fafc; }
        .modal-header h2 { font-size: 1.2rem; font-weight: 800; color: var(--text-dark); display: flex; align-items: center; gap: 8px; }
        .btn-close { background: none; border: none; font-size: 1.5rem; color: var(--text-muted); cursor: pointer; line-height: 1; }
        .btn-close:hover { color: var(--danger); }
        .modal-body { padding: 2rem; overflow-y: auto; }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1.25rem; }
        .full-width { grid-column: 1 / -1; }
        .form-group { display: flex; flex-direction: column; gap: 6px; }
        .form-group label { font-size: 0.8rem; font-weight: 700; color: var(--text-dark); }
        .form-control { padding: 0.75rem 1rem; border: 1px solid var(--border-light); border-radius: 8px; font-size: 0.9rem; font-family: inherit; color: var(--text-dark); background: #f8fafc; transition: all 0.2s; }
        .form-control:focus { outline: none; border-color: var(--primary); background: white; box-shadow: 0 0 0 3px var(--primary-light); }
        textarea.form-control { resize: vertical; min-height: 100px; }
        .modal-footer { padding: 1.25rem 2rem; border-top: 1px solid var(--border-light); background: #f8fafc; display: flex; justify-content: flex-end; gap: 10px; }
        .btn-cancel { background: white; color: var(--text-dark); border: 1px solid var(--border-light); padding: 0.75rem 1.25rem; border-radius: 8px; font-weight: 600; cursor: pointer; }
        .btn-cancel:hover { background: #f1f5f9; }

        /* CONFIRMATION MODAL (Delete / Restore / Permanent Delete) */
        .modal-card.delete-card { max-width: 440px; }
        .delete-body { padding: 2rem 2rem 1.5rem; text-align: center; }
        .delete-icon-wrap { width: 64px; height: 64px; margin: 0 auto 1.25rem; border-radius: 50%; background: #fee2e2; color: var(--danger); display: flex; align-items: center; justify-content: center; }
        .delete-icon-wrap svg { width: 30px; height: 30px; }
        .delete-body h2 { font-size: 1.25rem; font-weight: 800; color: var(--text-dark); margin-bottom: 0.5rem; }
        .delete-body p { font-size: 0.9rem; color: var(--text-muted); line-height: 1.5; }
        .delete-doc-name { display: block; margin-top: 0.75rem; padding: 0.6rem 1rem; background: #f8fafc; border: 1px solid var(--border-light); border-radius: 8px; font-weight: 700; font-size: 0.85rem; color: var(--text-dark); word-break: break-word; }
        .delete-card .modal-footer { justify-content: center; }
        .btn-danger { background: var(--danger); color: white; padding: 0.75rem 1.25rem; border-radius: 8px; border: none; font-size: 0.9rem; font-weight: 600; cursor: pointer; box-shadow: 0 4px 6px rgba(239, 68, 68, 0.25); transition: all 0.2s; font-family: inherit; }
        .btn-danger:hover { background: #dc2626; transform: translateY(-2px); }
        /* Tone variants (set by JavaScript): red = permanent delete, green = restore */
        .tone-success .delete-icon-wrap { background: #dcfce7; color: #16a34a; }
        .tone-success .btn-danger { background: #16a34a; box-shadow: 0 4px 6px rgba(22, 163, 74, 0.25); }
        .tone-success .btn-danger:hover { background: #15803d; }
    </style>
</head>
<body>

    <aside class="sidebar">
        <div class="brand">
            <img src="../assets/logo1.png" alt="Logo">
            ScholArchive
        </div>
        <div class="user-profile">
            <div class="avatar">
                <?= get_initials($admin['first_name'], $admin['last_name']) ?>
            </div>
            <div class="user-info">
                <h4><?= e($admin['first_name'] . ' ' . $admin['last_name']) ?></h4>
                <span>System Administrator</span>
            </div>
        </div>
        <ul class="nav-links">
            <li><a href="dashboard.php"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg> Dashboard</a></li>
            <li><a href="users.php"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg> Users</a></li>
            <li><a href="documents.php" class="active"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg> Documents</a></li>
            <li><a href="categories.php"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg> Categories</a></li>
            <li><a href="settings.php"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1 0-2.83 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg> Settings</a></li>
        </ul>
        <div class="logout-wrap">
            <a href="../logout.php" class="btn-logout">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg> 
                Logout
            </a>
        </div>
    </aside>

    <main class="main-content">
        <div class="header-top">
            <div class="page-titles">
                <?php if ($isArchive): ?>
                    <h1>Document Archive</h1>
                    <p>Deleted documents are kept here. Restore them or delete them permanently.</p>
                <?php else: ?>
                    <h1>Document Repository</h1>
                    <p>Manage, review, and organize uploaded capstones and research papers.</p>
                <?php endif; ?>
            </div>

            <div class="header-actions">
                <?php if ($isArchive): ?>
                    <a href="documents.php" class="btn-primary">Back to Documents</a>
                <?php else: ?>
                    <a href="documents.php?view=archive" class="btn-secondary">
                        Archive
                        <span class="count-badge"><?= $archiveCount ?></span>
                    </a>
                    <button type="button" class="btn-primary" onclick="openUploadModal()">Upload Document</button>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($success)): ?>
            <div class="alert alert-success">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                <?= e($success) ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
            <div class="alert alert-error">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <!-- Search & Filter bar -->
        <form method="GET" action="" class="filter-card">
            <input type="hidden" name="cat" value="<?= e($activeCat) ?>">
            <?php if ($isArchive): ?><input type="hidden" name="view" value="archive"><?php endif; ?>
            
            <div class="filter-primary-row">
                <!-- Category Pills (placed BEFORE the search bar) -->
                <div class="category-pills">
                    <?php $preserveURL = "&search=" . urlencode($search) . "&status=" . urlencode($status) . "&sort=" . urlencode($sort) . $viewParam; ?>
                    <a href="documents.php?cat=all<?= $preserveURL ?>" class="cat-pill <?= $activeCat === 'all' ? 'active' : '' ?>">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                        All Categories
                    </a>
                    
                    <?php foreach ($db_categories as $cat): 
                        $ui = getCategoryUI($cat['name']);
                    ?>
                        <a href="documents.php?cat=<?= $cat['id'] ?><?= $preserveURL ?>" class="cat-pill <?= $activeCat == $cat['id'] ? 'active' : '' ?>">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><?= $ui['icon'] ?></svg>
                            <?= e(str_replace(['BS ', 'Bachelor of Science in '], '', $cat['name'])) ?>
                        </a>
                    <?php endforeach; ?>
                </div>

                <!-- Search Bar -->
                <div class="search-row">
                    <svg class="search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="text" name="search" class="search-input" placeholder="Search by title, abstract, or keyword..." value="<?= e($search) ?>">
                </div>
            </div>
            
            <div class="controls-row">
                <div class="filters-group">
                    <?php if (!$isArchive): ?>
                    <select name="status" class="filter-select" onchange="this.form.submit()">
                        <option value="all">Status: All</option>
                        <option value="published" <?= $status === 'published' ? 'selected' : '' ?>>Status: Published</option>
                        <option value="draft" <?= $status === 'draft' ? 'selected' : '' ?>>Status: Draft</option>
                        <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Status: Pending Review</option>
                    </select>
                    <?php endif; ?>
                    
                    <a href="documents.php?cat=<?= e($activeCat) ?><?= $viewParam ?>" class="btn-add-filter">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        Clear Filters
                    </a>
                </div>
                
                <div class="sort-group">
                    <span>Sort by:</span>
                    <select name="sort" class="filter-select" onchange="this.form.submit()">
                        <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>><?= $isArchive ? 'Recently Archived' : 'Newest Uploads' ?></option>
                        <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>><?= $isArchive ? 'Oldest Archived' : 'Oldest Uploads' ?></option>
                        <option value="title_asc" <?= $sort === 'title_asc' ? 'selected' : '' ?>>Title (A-Z)</option>
                    </select>
                </div>
            </div>
        </form>

        <!-- Table Card -->
        <div class="table-card">
            <div class="table-scroll-wrap">
                <?php if (count($documents) > 0): ?>
                    <table>
                        <thead>
                            <tr>
                                <th>Document</th>
                                <th>Category</th>
                                <th>Status</th>
                                <th><?= $isArchive ? 'Date Archived' : 'Date Uploaded' ?></th>
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($documents as $doc): 
                                $catName = $categories_map[$doc['category_id']] ?? 'Unknown';
                                $shownDate = ($isArchive && !empty($doc['archived_at'])) ? $doc['archived_at'] : $doc['created_at'];
                                $uploaderName = $doc['first_name'] ? $doc['first_name'] . ' ' . $doc['last_name'] : 'System Admin';
                            ?>
                                <tr class="<?= (!$isArchive && $doc['status'] === 'pending') ? 'row-pending' : '' ?>">
                                    <td>
                                        <div class="doc-title-wrap">
                                            <a href="view_document.php?id=<?= $doc['id'] ?>" class="doc-title" title="Click to view full document details"><?= e($doc['title']) ?></a>
                                            <div class="doc-meta"><?= e($uploaderName) ?> &middot; <?= e($doc['pub_year']) ?></div>
                                        </div>
                                    </td>
                                    
                                    <td>
                                        <span class="cat-text"><?= e(str_replace(['BS ', 'Bachelor of Science in '], '', $catName)) ?></span>
                                    </td>
                                    
                                    <td>
                                        <?php if ($isArchive): ?>
                                            <span class="status-pill status-archived">Archived</span>
                                        <?php else: ?>
                                            <span class="status-pill status-<?= $doc['status'] ?>"><?= e($doc['status']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    
                                    <td class="date-text"><?= date('M j, Y', strtotime($shownDate)) ?></td>
                                    
                                    <td class="actions-cell">
                                        <div class="action-bar">

                                        <?php if ($isArchive): ?>

                                            <!-- ARCHIVE VIEW: Restore -->
                                            <button type="button" class="act act-restore" title="Restore this document"
                                                data-id="<?= $doc['id'] ?>"
                                                data-title="<?= e($doc['title']) ?>"
                                                onclick="openConfirmModal(this, 'restore')">Restore</button>

                                            <!-- ARCHIVE VIEW: Permanent Delete -->
                                            <button type="button" class="act act-delete" title="Delete this document permanently"
                                                data-id="<?= $doc['id'] ?>"
                                                data-title="<?= e($doc['title']) ?>"
                                                onclick="openConfirmModal(this, 'permanent')">Delete</button>

                                        <?php else: ?>
                                            
                                            <!-- Edit -->
                                            <button type="button" class="act act-edit" title="Edit document details"
                                                data-id="<?= $doc['id'] ?>"
                                                data-title="<?= e($doc['title']) ?>"
                                                data-authors="<?= e($doc['authors']) ?>"
                                                data-keywords="<?= e($doc['keywords']) ?>"
                                                data-cat="<?= $doc['category_id'] ?>"
                                                data-year="<?= e($doc['pub_year']) ?>"
                                                data-abstract="<?= e($doc['abstract']) ?>"
                                                onclick="openEditModal(this)">Edit</button>
                                            
                                            <!-- Approve / Publish / Unpublish -->
                                            <form method="POST" action="">
                                                <input type="hidden" name="action" value="toggle_status">
                                                <input type="hidden" name="doc_id" value="<?= $doc['id'] ?>">
                                                <input type="hidden" name="current_status" value="<?= $doc['status'] === 'pending' ? 'draft' : $doc['status'] ?>">
                                                
                                                <?php if ($doc['status'] === 'published'): ?>
                                                    <button type="submit" class="act act-draft" title="Hide this document (set to Draft)" onclick="return confirm('Change document visibility to Draft?');">Unpublish</button>
                                                <?php else: ?>
                                                    <button type="submit" class="act act-publish" title="<?= $doc['status'] === 'pending' ? 'Approve and publish this submission' : 'Publish this document' ?>" onclick="return confirm('Publish this document to the repository?');"><?= $doc['status'] === 'pending' ? 'Approve' : 'Publish' ?></button>
                                                <?php endif; ?>
                                            </form>

                                            <!-- Delete (opens confirmation modal, moves the document to the Archive) -->
                                            <button type="button" class="act act-delete" title="Delete this document"
                                                data-id="<?= $doc['id'] ?>"
                                                data-title="<?= e($doc['title']) ?>"
                                                onclick="openConfirmModal(this, 'archive')">Delete</button>

                                        <?php endif; ?>
                                            
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php for ($i = count($documents); $i < $perPage; $i++): ?>
                                <tr class="row-empty"><td colspan="5">&nbsp;</td></tr>
                            <?php endfor; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <div class="empty-state">
                        <?php if ($isArchive): ?>
                            <h3>The Archive Is Empty</h3>
                            <p>Documents you delete will appear here, where you can restore them or remove them permanently.</p>
                        <?php else: ?>
                            <h3>No Documents Match This Filter</h3>
                            <p>There are no capstones uploaded for this specific program or search criteria yet.</p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($totalDocs > 0): ?>
                <!-- PAGINATION -->
                <div class="pagination-bar">
                    <div class="pagination-info">
                        Showing <strong><?= $showFrom ?>&ndash;<?= $showTo ?></strong> of <strong><?= $totalDocs ?></strong> document<?= $totalDocs === 1 ? '' : 's' ?>
                    </div>

                    <?php if ($totalPages > 1): ?>
                        <nav class="pagination" aria-label="Document pages">
                            <a href="<?= e(page_url($page - 1)) ?>" class="page-link <?= $page <= 1 ? 'disabled' : '' ?>">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
                                Prev
                            </a>

                            <?php
                            $lastShown = 0;
                            for ($i = 1; $i <= $totalPages; $i++):
                                if ($i === 1 || $i === $totalPages || abs($i - $page) <= 1):
                                    if ($lastShown && $i - $lastShown > 1): ?>
                                        <span class="page-ellipsis">&hellip;</span>
                                    <?php endif; ?>
                                    <a href="<?= e(page_url($i)) ?>" class="page-link <?= $i === $page ? 'current' : '' ?>" <?= $i === $page ? 'aria-current="page"' : '' ?>><?= $i ?></a>
                                    <?php $lastShown = $i;
                                endif;
                            endfor; ?>

                            <a href="<?= e(page_url($page + 1)) ?>" class="page-link <?= $page >= $totalPages ? 'disabled' : '' ?>">
                                Next
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
                            </a>
                        </nav>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </main>

    <!-- 1. EMBEDDED UPLOAD DOCUMENT MODAL -->
    <div id="uploadModal" class="modal-overlay">
        <form action="" method="POST" enctype="multipart/form-data" class="modal-card">
            <input type="hidden" name="action" value="upload">
            <div class="modal-header">
                <h2>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                    Upload New Document
                </h2>
                <button type="button" class="btn-close" onclick="closeUploadModal()">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group full-width">
                        <label>Research Title</label>
                        <input type="text" name="title" class="form-control" required placeholder="Enter capstone or research title">
                    </div>
                    <div class="form-group full-width">
                        <label>Authors / Researchers</label>
                        <input type="text" name="authors" class="form-control" required placeholder="e.g., J. Cruz, M. Reyes">
                    </div>
                    <div class="form-group full-width">
                        <label>Keywords / Tags</label>
                        <input type="text" name="keywords" class="form-control" required placeholder="e.g., PHP, MySQL, Inventory System (Comma separated)">
                    </div>
                    <div class="form-group">
                        <label>Category / Program</label>
                        <select name="category_id" class="form-control" required>
                            <option value="">Select Category...</option>
                            <?php foreach ($db_categories as $cat): ?>
                                <option value="<?= $cat['id'] ?>"><?= e($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Publication Year</label>
                        <select name="pub_year" class="form-control" required>
                            <?php foreach ($years as $y): ?>
                                <option value="<?= $y ?>" <?= $y == $currentYear ? 'selected' : '' ?>><?= $y ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group full-width">
                        <label>Research Abstract</label>
                        <textarea name="abstract" class="form-control" required placeholder="Paste the abstract summary here..."></textarea>
                    </div>
                    <div class="form-group">
                        <label>Initial Status</label>
                        <select name="status" class="form-control">
                            <option value="published">Published (Visible)</option>
                            <option value="draft">Draft (Hidden)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Attach PDF File (.pdf)</label>
                        <input type="file" name="document_file" class="form-control" accept="application/pdf" required style="padding: 7px;">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="closeUploadModal()">Cancel</button>
                <button type="submit" class="btn-primary">Upload Document</button>
            </div>
        </form>
    </div>

    <!-- 2. EMBEDDED EDIT DOCUMENT MODAL -->
    <div id="editModal" class="modal-overlay">
        <form action="" method="POST" class="modal-card">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="doc_id" id="edit_doc_id">
            
            <div class="modal-header">
                <h2>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="var(--primary)" stroke-width="2.5"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                    Edit Document Details
                </h2>
                <button type="button" class="btn-close" onclick="closeEditModal()">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-group full-width">
                        <label>Research Title</label>
                        <input type="text" name="title" id="edit_title" class="form-control" required>
                    </div>
                    <div class="form-group full-width">
                        <label>Authors / Researchers</label>
                        <input type="text" name="authors" id="edit_authors" class="form-control" required>
                    </div>
                    <div class="form-group full-width">
                        <label>Keywords / Tags</label>
                        <input type="text" name="keywords" id="edit_keywords" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>Category / Program</label>
                        <select name="category_id" id="edit_category_id" class="form-control" required>
                            <?php foreach ($db_categories as $cat): ?>
                                <option value="<?= $cat['id'] ?>"><?= e($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Publication Year</label>
                        <select name="pub_year" id="edit_pub_year" class="form-control" required>
                            <?php foreach ($years as $y): ?>
                                <option value="<?= $y ?>"><?= $y ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group full-width">
                        <label>Research Abstract</label>
                        <textarea name="abstract" id="edit_abstract" class="form-control" required></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="closeEditModal()">Cancel</button>
                <button type="submit" class="btn-primary">Save Changes</button>
            </div>
        </form>
    </div>

    <!-- 3. CONFIRMATION MODAL (one modal reused for: Delete -> Archive, Restore, Permanent Delete) -->
    <div id="confirmModal" class="modal-overlay">
        <form action="" method="POST" class="modal-card delete-card" id="confirmCard">
            <input type="hidden" name="action" id="confirm_action" value="archive">
            <input type="hidden" name="doc_id" id="confirm_doc_id">

            <div class="delete-body">
                <div class="delete-icon-wrap">
                    <svg id="confirm_icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"></svg>
                </div>
                <h2 id="confirm_title"></h2>
                <p id="confirm_text"></p>
                <span class="delete-doc-name" id="confirm_doc_title"></span>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="closeConfirmModal()">Cancel</button>
                <button type="submit" class="btn-danger" id="confirm_btn"></button>
            </div>
        </form>
    </div>

    <!-- SCRIPT FOR MODALS & LOGIC -->
    <script>
        // Upload Modal Logic
        const uploadModal = document.getElementById('uploadModal');
        function openUploadModal() {
            uploadModal.classList.add('active');
            document.body.style.overflow = 'hidden';
        }
        function closeUploadModal() {
            uploadModal.classList.remove('active');
            document.body.style.overflow = '';
        }

        // Edit Modal Logic
        const editModal = document.getElementById('editModal');
        function openEditModal(btn) {
            document.getElementById('edit_doc_id').value = btn.getAttribute('data-id');
            document.getElementById('edit_title').value = btn.getAttribute('data-title');
            document.getElementById('edit_authors').value = btn.getAttribute('data-authors');
            document.getElementById('edit_keywords').value = btn.getAttribute('data-keywords');
            document.getElementById('edit_category_id').value = btn.getAttribute('data-cat');
            document.getElementById('edit_pub_year').value = btn.getAttribute('data-year');
            document.getElementById('edit_abstract').value = btn.getAttribute('data-abstract');
            
            editModal.classList.add('active');
            document.body.style.overflow = 'hidden';
        }
        function closeEditModal() {
            editModal.classList.remove('active');
            document.body.style.overflow = '';
        }

        // Confirmation Modal Logic (Delete -> Archive / Restore / Permanent Delete)
        const confirmModal = document.getElementById('confirmModal');
        const confirmCard = document.getElementById('confirmCard');
        const trashIcon = '<path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/>';
        const restoreIcon = '<polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/>';
        const confirmTypes = {
            archive: {
                action: 'archive', tone: '',
                title: 'Delete Document?',
                text: 'This document will be moved to the Archive and hidden from the repository. You can restore it from the Archive at any time.',
                button: 'Yes, Delete', icon: trashIcon
            },
            restore: {
                action: 'restore', tone: 'tone-success',
                title: 'Restore Document?',
                text: 'This document will be moved back to the repository as a draft. You can publish it again when you are ready.',
                button: 'Yes, Restore', icon: restoreIcon
            },
            permanent: {
                action: 'delete_permanent', tone: '',
                title: 'Delete Permanently?',
                text: 'This will permanently delete the document and its PDF file from the system. This action cannot be undone.',
                button: 'Delete Permanently', icon: trashIcon
            }
        };
        function openConfirmModal(btn, type) {
            const cfg = confirmTypes[type];
            document.getElementById('confirm_action').value = cfg.action;
            document.getElementById('confirm_doc_id').value = btn.getAttribute('data-id');
            document.getElementById('confirm_doc_title').textContent = btn.getAttribute('data-title');
            document.getElementById('confirm_title').textContent = cfg.title;
            document.getElementById('confirm_text').textContent = cfg.text;
            document.getElementById('confirm_btn').textContent = cfg.button;
            document.getElementById('confirm_icon').innerHTML = cfg.icon;
            confirmCard.className = 'modal-card delete-card ' + cfg.tone;
            confirmModal.classList.add('active');
            document.body.style.overflow = 'hidden';
        }
        function closeConfirmModal() {
            confirmModal.classList.remove('active');
            document.body.style.overflow = '';
        }

        // The Upload, Edit and Confirmation modals close only with the X / Cancel button inside them:
        // clicking the dark area outside does nothing.
    </script>
</body>
</html>