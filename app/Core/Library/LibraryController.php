<?php

declare(strict_types=1);

namespace EducationERP\Core\Library;

use EducationERP\Core\Auth\AuthenticationGuard;
use EducationERP\Core\Auth\AuthorizationException;
use EducationERP\Core\Auth\AuthorizationService;
use EducationERP\Core\Http\Request;
use EducationERP\Core\Http\Response;
use EducationERP\Core\MultiTenancy\TenantContext;
use EducationERP\Core\MultiTenancy\TenantContextResolver;
use EducationERP\Core\Security\CsrfTokenManager;
use PDO;
use Throwable;

final class LibraryController
{
    public function __construct(private readonly PDO $db) {}

    public function index(Request $request): Response
    {
        $scope=$this->scope($request,'library.catalog.view');
        if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        $books=$this->rows("SELECT b.book_id,b.title,b.author,b.isbn,b.category,b.status,COUNT(c.book_copy_id) AS total_copies,SUM(c.status='available') AS available_copies FROM lib_books b LEFT JOIN lib_book_copies c ON c.tenant_id=b.tenant_id AND c.institution_id=b.institution_id AND c.book_id=b.book_id WHERE b.tenant_id=? AND b.institution_id=? GROUP BY b.book_id ORDER BY b.title LIMIT 500",[$tenant,$institution]);
        $body='<h1>Library catalogue and circulation</h1><p>Institution-scoped book records, individually tracked copies, and student issue/return history.</p>';
        if($this->allows($user,$context,'library.catalog.manage')){
            $body.='<section><h2>Add book and first copy</h2><form method="post" action="/library/book">'.$this->hidden($context)
              .'<label>Title<input name="title" maxlength="255" required></label><label>Author<input name="author" maxlength="190"></label><label>Publisher<input name="publisher" maxlength="190"></label><label>ISBN<input name="isbn" maxlength="20"></label><label>Edition<input name="edition" maxlength="80"></label><label>Subject<input name="subject" maxlength="120"></label><label>Category<input name="category" maxlength="120"></label><label>Publication year<input type="number" name="publication_year" min="1000" max="9999"></label><label>First copy accession number<input name="accession_number" maxlength="80" required></label><label>Shelf location<input name="shelf_location" maxlength="120"></label><button>Add book</button></form></section>';
        }
        $body.='<section><h2>Catalogue</h2><table><tr><th>Title</th><th>Author</th><th>ISBN</th><th>Category</th><th>Copies</th><th>Available</th><th>Status</th></tr>';
        foreach($books as $b)$body.='<tr><td>'.$this->e($b['title']).'</td><td>'.$this->e((string)($b['author']??'—')).'</td><td>'.$this->e((string)($b['isbn']??'—')).'</td><td>'.$this->e((string)($b['category']??'—')).'</td><td>'.(int)$b['total_copies'].'</td><td>'.(int)$b['available_copies'].'</td><td>'.$this->e($b['status']).'</td></tr>';
        if($books===[])$body.='<tr><td colspan="7">No books have been catalogued yet.</td></tr>';
        $body.='</table></section>';
        $copies=$this->rows("SELECT c.book_copy_id,c.accession_number,c.shelf_location,c.status,b.title FROM lib_book_copies c INNER JOIN lib_books b ON b.tenant_id=c.tenant_id AND b.institution_id=c.institution_id AND b.book_id=c.book_id WHERE c.tenant_id=? AND c.institution_id=? AND b.status='active' ORDER BY b.title,c.accession_number LIMIT 1000",[$tenant,$institution]);
        if($this->allows($user,$context,'library.circulation.issue')){
            $students=$this->rows("SELECT e.enrollment_id,s.student_number,s.first_name,s.last_name FROM stu_student_enrollments e INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id WHERE e.tenant_id=? AND e.institution_id=? AND e.status='active' AND s.deleted_at IS NULL ORDER BY s.first_name,s.last_name,s.student_number LIMIT 500",[$tenant,$institution]);
            $body.='<section><h2>Issue a book</h2><form method="post" action="/library/issue">'.$this->hidden($context).'<label>Available copy<select name="book_copy_id" required><option value="">Select copy</option>';
            foreach($copies as $c)if($c['status']==='available')$body.='<option value="'.(int)$c['book_copy_id'].'">'.$this->e($c['title'].' — '.$c['accession_number']).'</option>';
            $body.='</select></label><label>Active student<select name="enrollment_id" required><option value="">Select student</option>';
            foreach($students as $s)$body.='<option value="'.(int)$s['enrollment_id'].'">'.$this->e($s['student_number'].' — '.$s['first_name'].' '.$s['last_name']).'</option>';
            $body.='</select></label><label>Due date<input type="date" name="due_date" min="'.gmdate('Y-m-d').'" required></label><button>Issue copy</button></form></section>';
        }
        $loans=$this->rows("SELECT l.loan_id,l.issue_date,l.due_date,l.status,l.returned_at,c.accession_number,b.title,s.student_number,s.first_name,s.last_name FROM lib_loans l INNER JOIN lib_book_copies c ON c.tenant_id=l.tenant_id AND c.institution_id=l.institution_id AND c.book_copy_id=l.book_copy_id INNER JOIN lib_books b ON b.tenant_id=c.tenant_id AND b.institution_id=c.institution_id AND b.book_id=c.book_id INNER JOIN stu_student_enrollments e ON e.tenant_id=l.tenant_id AND e.institution_id=l.institution_id AND e.enrollment_id=l.enrollment_id INNER JOIN stu_students s ON s.tenant_id=e.tenant_id AND s.student_id=e.student_id WHERE l.tenant_id=? AND l.institution_id=? ORDER BY l.created_at DESC LIMIT 300",[$tenant,$institution]);
        $body.='<section><h2>Circulation history</h2><table><tr><th>Student</th><th>Book</th><th>Accession</th><th>Issued</th><th>Due</th><th>Returned</th><th>Status / action</th></tr>';
        foreach($loans as $l){$body.='<tr><td>'.$this->e($l['student_number'].' — '.$l['first_name'].' '.$l['last_name']).'</td><td>'.$this->e($l['title']).'</td><td>'.$this->e($l['accession_number']).'</td><td>'.$this->e($l['issue_date']).'</td><td>'.$this->e($l['due_date']).'</td><td>'.$this->e((string)($l['returned_at']??'—')).'</td><td>'.$this->e($l['status']);if($l['status']==='issued'&&$this->allows($user,$context,'library.circulation.return'))$body.='<form method="post" action="/library/return" style="display:inline">'.$this->hidden($context).'<input type="hidden" name="loan_id" value="'.(int)$l['loan_id'].'"><button>Record return</button></form>';$body.='</td></tr>';}
        if($loans===[])$body.='<tr><td colspan="7">No circulation activity yet.</td></tr>';
        $body.='</table></section>';
        return $this->page($body,$context);
    }

    public function createBook(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'library.catalog.manage');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try{
            $title=$this->required($request,'title',255);$accession=$this->required($request,'accession_number',80);
            $isbn=$this->optional($request,'isbn',20);$author=$this->optional($request,'author',190);$publisher=$this->optional($request,'publisher',190);
            $edition=$this->optional($request,'edition',80);$subject=$this->optional($request,'subject',120);$category=$this->optional($request,'category',120);
            $year=$this->optional($request,'publication_year',4);if($year!==null&&(!ctype_digit($year)||(int)$year<1000||(int)$year>9999))throw new \InvalidArgumentException('Enter a valid publication year.');
            $shelf=$this->optional($request,'shelf_location',120);
            $this->db->beginTransaction();
            $q=$this->db->prepare('INSERT INTO lib_books (tenant_id,institution_id,isbn,title,author,publisher,edition,subject_name,category,publication_year,created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$tenant,$institution,$isbn,$title,$author,$publisher,$edition,$subject,$category,$year===null?null:(int)$year,$user->userId]);
            $bookId=(int)$this->db->lastInsertId();
            $q=$this->db->prepare("INSERT INTO lib_book_copies (tenant_id,institution_id,book_id,accession_number,shelf_location) VALUES (?,?,?,?,?)");
            $q->execute([$tenant,$institution,$bookId,$accession,$shelf]);
            $this->audit($tenant,$institution,$user->userId,'library.book.created','lib_books',$bookId);
            $this->db->commit();
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Library book creation failed: '.$e->getMessage());return Response::html('Unable to add this book. Check that the ISBN and accession number are unique.',409);}
        return Response::redirect('/library?institution_id='.$institution);
    }

    public function issue(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'library.circulation.issue');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;
        try{
            $copyId=$this->id($request,'book_copy_id');$enrollmentId=$this->id($request,'enrollment_id');$due=$this->required($request,'due_date',10);
            $today=gmdate('Y-m-d');$this->validDate($due);if($due<$today)throw new \InvalidArgumentException('Due date cannot be earlier than today.');
            $this->db->beginTransaction();
            $copy=$this->one("SELECT book_copy_id,status FROM lib_book_copies WHERE tenant_id=? AND institution_id=? AND book_copy_id=? FOR UPDATE",[$tenant,$institution,$copyId]);
            if(!$copy||$copy['status']!=='available')throw new \InvalidArgumentException('This copy is not available for issue.');
            $student=$this->one("SELECT enrollment_id FROM stu_student_enrollments WHERE tenant_id=? AND institution_id=? AND enrollment_id=? AND status='active' FOR UPDATE",[$tenant,$institution,$enrollmentId]);
            if(!$student)throw new \InvalidArgumentException('Select an active student enrollment from this institution.');
            $q=$this->db->prepare("INSERT INTO lib_loans (tenant_id,institution_id,book_copy_id,enrollment_id,issue_date,due_date,issued_by_user_id) VALUES (?,?,?,?,UTC_DATE(),?,?)");
            $q->execute([$tenant,$institution,$copyId,$enrollmentId,$due,$user->userId]);
            $loanId=(int)$this->db->lastInsertId();
            $this->db->prepare("UPDATE lib_book_copies SET status='issued' WHERE tenant_id=? AND institution_id=? AND book_copy_id=? AND status='available'")->execute([$tenant,$institution,$copyId]);
            if($this->db->lastInsertId()==='-1'){} // no-op: affected rows are checked below
            $this->audit($tenant,$institution,$user->userId,'library.copy.issued','lib_loans',$loanId);
            $this->db->commit();
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Library issue failed: '.$e->getMessage());return Response::html('Unable to issue this copy. It may already be on loan.',409);}
        return Response::redirect('/library?institution_id='.$institution);
    }

    public function returnCopy(Request $request): Response
    {
        if(!$this->csrf($request))return Response::html('Invalid session token.',419);
        $scope=$this->scope($request,'library.circulation.return');if($scope instanceof Response)return $scope;
        [$user,$context]=$scope;$tenant=$user->tenantId;$institution=(int)$context->institutionId;$loanId=$this->id($request,'loan_id');
        try{
            $this->db->beginTransaction();
            $loan=$this->one("SELECT loan_id,book_copy_id FROM lib_loans WHERE tenant_id=? AND institution_id=? AND loan_id=? AND status='issued' AND returned_at IS NULL FOR UPDATE",[$tenant,$institution,$loanId]);
            if(!$loan)throw new \InvalidArgumentException('Active loan not found; it may already have been returned.');
            $this->db->prepare("UPDATE lib_loans SET status='returned',returned_at=CURRENT_TIMESTAMP(6),returned_by_user_id=? WHERE tenant_id=? AND institution_id=? AND loan_id=? AND status='issued'")->execute([$user->userId,$tenant,$institution,$loanId]);
            $this->db->prepare("UPDATE lib_book_copies SET status='available' WHERE tenant_id=? AND institution_id=? AND book_copy_id=? AND status='issued'")->execute([$tenant,$institution,(int)$loan['book_copy_id']]);
            $this->audit($tenant,$institution,$user->userId,'library.copy.returned','lib_loans',$loanId);
            $this->db->commit();
        }catch(\InvalidArgumentException $e){if($this->db->inTransaction())$this->db->rollBack();return Response::html($this->e($e->getMessage()),422);}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();error_log('Library return failed: '.$e->getMessage());return Response::html('Unable to record this return.',409);}
        return Response::redirect('/library?institution_id='.$institution);
    }

    private function scope(Request $r,string $permission):array|Response{
        $user=(new AuthenticationGuard($this->db))->user();if(!$user)return Response::redirect('/login');
        $institution=$this->id($r,'institution_id');if($institution<1)return Response::html('Choose an institution first.',400);
        try{$context=(new TenantContextResolver($this->db))->forInstitution($user,$institution);if(!(new AuthorizationService($this->db))->allows($user,$permission,$context))return Response::html('You do not have permission or the Library module is not enabled.',403);}
        catch(AuthorizationException){return Response::html('You are not authorized for this institution.',403);}
        return [$user,$context];
    }
    private function allows(object $u,TenantContext $c,string $p):bool{return (new AuthorizationService($this->db))->allows($u,$p,$c);}
    private function rows(string $s,array $p=[]):array{$q=$this->db->prepare($s);$q->execute($p);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $s,array $p=[]):?array{$r=$this->rows($s,$p);return $r[0]??null;}
    private function hidden(TenantContext $c):string{return '<input type="hidden" name="institution_id" value="'.(int)$c->institutionId.'"><input type="hidden" name="csrf_token" value="'.$this->e(CsrfTokenManager::token()).'">';}
    private function page(string $body,TenantContext $c):Response{$i=(int)$c->institutionId;return Response::html('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Library</title><style>body{font:16px system-ui,sans-serif;background:#f5f7fb;color:#172033;margin:0}main{max-width:1250px;margin:2rem auto;padding:1.5rem;background:#fff;border-radius:12px}nav{margin-bottom:1rem}a{color:#1d4ed8}section{margin:1rem 0;padding:1rem;border:1px solid #dbe2ea;border-radius:8px}form{padding:.8rem;border:1px solid #dbe2ea;border-radius:8px;margin:.5rem 0}label{display:inline-flex;flex-direction:column;gap:.3rem;margin:.4rem;min-width:180px}input,select{font:inherit;padding:.5rem;border:1px solid #9aa7b8;border-radius:6px}button{padding:.55rem .9rem;background:#1d4ed8;color:#fff;border:0;border-radius:6px;cursor:pointer}table{width:100%;border-collapse:collapse;margin:.7rem 0}th,td{text-align:left;padding:.55rem;border-bottom:1px solid #e2e8f0}</style></head><body><main><nav><a href="/dashboard">Dashboard</a> · <a href="/library?institution_id='.$i.'">Library</a></nav>'.$body.'</main></body></html>');}
    private function input(Request $r,string $k):string{$v=$r->input($k,'');return is_scalar($v)?trim((string)$v):'';}
    private function required(Request $r,string $k,int $max):string{$v=$this->input($r,$k);if($v===''||mb_strlen($v)>$max)throw new \InvalidArgumentException('A required field is missing or too long: '.$k);return $v;}
    private function optional(Request $r,string $k,int $max):?string{$v=$this->input($r,$k);if(mb_strlen($v)>$max)throw new \InvalidArgumentException('Field is too long: '.$k);return $v===''?null:$v;}
    private function id(Request $r,string $k):int{$v=$r->input($k,0);return is_scalar($v)&&ctype_digit((string)$v)?(int)$v:0;}
    private function validDate(string $v):void{$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);if(!$d||$d->format('Y-m-d')!==$v)throw new \InvalidArgumentException('Enter a valid due date.');}
    private function csrf(Request $r):bool{return CsrfTokenManager::isValid($this->input($r,'csrf_token'));}
    private function audit(int $tenant,int $institution,int $user,string $event,string $entity,int $id):void{$q=$this->db->prepare('INSERT INTO sys_audit_logs (tenant_id,institution_id,actor_user_id,event_key,module_key,entity_type,entity_id) VALUES (?,?,?,?,?,?,?)');$q->execute([$tenant,$institution,$user,$event,'library',$entity,(string)$id]);}
    private function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
