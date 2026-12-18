<?php
namespace App\Controller;
use PDO;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
final class PanelController extends AbstractController
{
    private function db(): PDO
    {
        return new PDO(
            $_ENV["DATABASE_URL"] ?? $_SERVER["DATABASE_URL"],
            "opspanel",
            "password",
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }
    private function audit(
        Request $r,
        string $action,
        string $result,
        string $target = ""
    ): void {
        $s = $r->getSession();
        $login = (string) $s->get("login", "anonymous");
        try {
            $db = $this->db();
            $q = $db->prepare(
                "INSERT INTO audit_log(actor_id,actor_login,action,target,result,ip_address) VALUES(?,?,?,?,?,?)"
            );
            $q->execute([
                $s->get("uid"),
                $login,
                $action,
                $target,
                $result,
                $r->getClientIp() ?? "unknown",
            ]);
        } catch (\Throwable $e) {
            error_log("Audit DB failed");
        }
        // Le service syslog local doit être configuré pour conserver ces événements hors du contrôle de www-data.
        openlog("opspanel", LOG_PID, LOG_AUTHPRIV);
        syslog(
            LOG_NOTICE,
            json_encode(
                [
                    "actor" => $login,
                    "action" => $action,
                    "target" => $target,
                    "result" => $result,
                    "ip" => $r->getClientIp(),
                ],
                JSON_UNESCAPED_UNICODE
            )
        );
        closelog();
    }
    private function guard(Request $r, int $maxRole = 3): ?Response
    {
        $s = $r->getSession();
        if (!$s->has("uid")) {
            return $this->redirectToRoute("login");
        }
        if ((int) $s->get("role") > $maxRole) {
            $this->audit($r, "access_denied", "denied", $r->getPathInfo());
            return new Response("Accès refusé", 403);
        }
        return null;
    }
    #[Route("/login", name: "login", methods: ["GET", "POST"])]
    public function login(Request $r): Response
    {
        if ($r->isMethod("POST")) {
            if (
                !$this->isCsrfTokenValid(
                    "login",
                    (string) $r->request->get("_token")
                )
            ) {
                $this->audit($r, "login", "denied");
                return new Response("Jeton invalide", 403);
            }
            $q = $this->db()->prepare(
                "SELECT * FROM users WHERE login=? AND active=1"
            );
            $q->execute([(string) $r->request->get("login")]);
            $u = $q->fetch(PDO::FETCH_ASSOC);
            if (
                $u &&
                password_verify(
                    (string) $r->request->get("password"),
                    $u["password_hash"]
                )
            ) {
                $r->getSession()->migrate(true);
                $r->getSession()->set("uid", $u["id"]);
                $r->getSession()->set("login", $u["login"]);
                $r->getSession()->set("role", $u["role_id"]);
                $this->audit($r, "login", "success");
                return $this->redirectToRoute("dashboard");
            }
            $this->audit($r, "login", "failure");
            $this->addFlash("danger", "Identifiants invalides");
        }
        return $this->render("login.html.twig");
    }
    #[Route("/logout", name: "logout", methods: ["POST"])]
    public function logout(Request $r): Response
    {
        if (
            !$this->isCsrfTokenValid(
                "logout",
                (string) $r->request->get("_token")
            )
        ) {
            return new Response("Jeton invalide", 403);
        }
        $this->audit($r, "logout", "success");
        $r->getSession()->invalidate();
        return $this->redirectToRoute("login");
    }
    #[Route("/", name: "dashboard", methods: ["GET"])]
    public function dashboard(Request $r): Response
    {
        if ($x = $this->guard($r)) {
            return $x;
        }
        $mem = @file("/proc/meminfo") ?: [];
        $values = [];
        foreach ($mem as $line) {
            if (preg_match("/^(MemTotal|MemAvailable):\s+(\d+)/", $line, $m)) {
                $values[$m[1]] = round($m[2] / 1024);
            }
        }
        $load = sys_getloadavg();
        return $this->render("dashboard.html.twig", [
            "memory" => $values,
            "load" => $load,
            "disk" => round(
                (1 - disk_free_space("/") / disk_total_space("/")) * 100,
                1
            ),
            "uptime" => trim(
                explode(" ", @file_get_contents("/proc/uptime") ?: "0")[0]
            ),
            "sampled" => date("c"),
        ]);
    }
    #[Route("/audit", name: "audit", methods: ["GET"])]
    public function auditPage(Request $r): Response
    {
        if ($x = $this->guard($r, 1)) {
            return $x;
        }
        $q = $this->db()->query(
            "SELECT actor_login,action,target,result,ip_address,created_at FROM audit_log ORDER BY created_at DESC LIMIT 100"
        );
        return $this->render("audit.html.twig", [
            "rows" => $q->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }
    #[Route("/accounts", name: "accounts", methods: ["GET", "POST"])]
    public function accounts(Request $r): Response
    {
        if ($x = $this->guard($r, 2)) {
            return $x;
        }
        if ($r->isMethod("POST")) {
            if (
                !$this->isCsrfTokenValid(
                    "create",
                    (string) $r->request->get("_token")
                )
            ) {
                $this->audit($r, "create_user", "denied");
                return new Response("Jeton invalide", 403);
            }
            $login = (string) $r->request->get("login");
            $group = (string) $r->request->get("group");
            $password = (string) $r->request->get("password");
            if (
                !preg_match('/^[a-z][a-z0-9_-]{2,30}$/D', $login) ||
                !preg_match('/^[a-z][a-z0-9_-]{2,30}$/D', $group) ||
                strlen($password) < 12
            ) {
                $this->audit($r, "create_user", "rejected");
                $this->addFlash("danger", "Paramètres invalides");
            } else {
                $proc = proc_open(
                    [
                        "/usr/bin/sudo",
                        "-n",
                        "/usr/local/libexec/opspanel/create-user",
                        $login,
                        $group,
                    ],
                    [
                        0 => ["pipe", "r"],
                        1 => ["pipe", "w"],
                        2 => ["pipe", "w"],
                    ],
                    $pipes
                );
                if (is_resource($proc)) {
                    fwrite($pipes[0], $password . "\n");
                    fclose($pipes[0]);
                    $out = stream_get_contents($pipes[1]);
                    fclose($pipes[1]);
                    $err = stream_get_contents($pipes[2]);
                    fclose($pipes[2]);
                    $code = proc_close($proc);
                    $this->audit(
                        $r,
                        "create_user",
                        $code === 0 ? "success" : "failure",
                        $login
                    );
                    $this->addFlash(
                        $code === 0 ? "success" : "danger",
                        $code === 0 ? "Compte créé" : "Création refusée"
                    );
                }
            }
        }
        return $this->render("accounts.html.twig");
    }
}
