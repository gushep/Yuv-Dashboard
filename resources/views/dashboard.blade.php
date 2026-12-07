<!DOCTYPE html>
<html lang="pt-BR" data-theme="{{ auth()->user()->theme->value }}">
<head>
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Yuv Sprint Metrics</title>
@include('pwa-head')
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script src="{{ URL::versioned('theme.js') }}"></script>
<script src="{{ URL::versioned('account-menu.js') }}"></script>
<script>window.USER_AVATARS = @json(App\Models\User::avatarMap());</script>
<script src="{{ URL::versioned('avatars.js') }}"></script>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600;700&family=DM+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
:root{
  --blue:#1d6ef5;--blue-lt:#4d8ef7;--blue-bg:#eff5ff;--blue-bg2:#ddeaff;
  --green:#16a34a;--green-bg:#f0fdf4;--green-bd:#bbf7d0;
  --red:#dc2626;--red-bg:#fef2f2;--red-bd:#fecaca;
  --yellow:#d97706;--yel-bg:#fffbeb;--yel-bd:#fde68a;
  --purple:#7c3aed;--teal:#0d9488;
  --bg:#f0f2f8;--sidebar:#ffffff;--card:#ffffff;--border:#e5e9f5;
  --text:#0d1117;--text2:#4b5568;--muted:#94a3b8;
  --shadow:0 1px 8px rgba(0,0,0,.06);--shadow-md:0 4px 20px rgba(0,0,0,.1);
  --sidebar-w:230px;--sidebar-rail-w:64px;--topbar-h:52px;
}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{font-family:'DM Sans',sans-serif;background:var(--bg);color:var(--text);min-height:100vh}

/* SIDEBAR */
.sidebar{width:var(--sidebar-w);min-height:100vh;background:var(--sidebar);border-right:1px solid var(--border);display:flex;flex-direction:column;position:fixed;top:0;left:0;bottom:0;z-index:50;transform:translateX(-100%);transition:transform .25s ease,width .2s ease;box-shadow:var(--shadow);overflow:hidden}
.sidebar.open{transform:translateX(0)}
.sidebar-logo{height:var(--topbar-h);padding:0 14px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between}
.logo-text{display:flex;align-items:center;gap:9px;font-size:14px;font-weight:700;color:var(--text);letter-spacing:-.02em}
.sidebar-brand-image{display:block;width:72px;height:auto}
.logo-dot{width:7px;height:7px;border-radius:50%;background:var(--blue);display:inline-block;margin-right:6px}
.sidebar-close{display:flex;align-items:center;justify-content:center;width:26px;height:26px;border-radius:6px;cursor:pointer;color:var(--muted);border:none;background:transparent;transition:background .15s}
.sidebar-close:hover{background:var(--bg);color:var(--text)}
.sidebar-nav{flex:1;padding:10px 0;overflow-y:auto}
.nav-item,.sidebar-action{display:flex;align-items:center;gap:12px;width:100%;padding:9px 20px;border:0;border-left:2px solid transparent;background:transparent;font:inherit;font-size:13px;font-weight:500;text-align:left;white-space:nowrap;cursor:pointer;color:var(--text2);transition:all .15s;user-select:none}
.nav-item:hover,.sidebar-action:hover{color:var(--blue);background:var(--blue-bg)}
.nav-item.active{color:var(--blue);border-left-color:var(--blue);background:var(--blue-bg);font-weight:600}
.nav-item:focus-visible,.sidebar-action:focus-visible{outline:2px solid var(--blue);outline-offset:-2px}
.nav-item svg,.sidebar-action svg{width:20px;height:20px;flex-shrink:0}
/* Botão do tour da tela, sempre no canto direito da barra superior */
.tb-tour{display:inline-flex;align-items:center;gap:6px;flex:none;margin-left:12px;padding:5px 11px;border:1px solid var(--border);border-radius:999px;background:var(--card);color:var(--text2);font:inherit;font-size:12px;font-weight:600;cursor:pointer}
.tb-tour[hidden]{display:none}
.tb-tour svg{width:16px;height:16px}
.tb-tour:hover{color:var(--blue);border-color:var(--blue);background:var(--blue-bg)}
.tb-tour:focus-visible{outline:2px solid var(--blue);outline-offset:2px}
@media(max-width:640px){.tb-tour span{display:none}.tb-tour{padding:5px 7px}}
/* Telas que escondem o título e o intervalo de sprints da barra: o botão continua no canto direito */
body:is(.capacity-view,.consumption-view,.release-view) .topbar>.tb-tour{margin-left:auto}
/* "Ver card" e "Ver detalhes" abrem o modal de tarefas: botão com cara de link */
button:is(.release-card-link,.fire-task-link){border:0;background:none;font:inherit;cursor:pointer;padding:0;text-align:left}
/* Foto de perfil dentro dos círculos de iniciais das telas (public/avatars.js) */
.av-photo{display:block;width:100%;height:100%;object-fit:cover;border-radius:inherit}
:is(.cap-avatar,.cer-av,.tower-avatar,.td-avatar,.pp-avatar,.tv-avatar):has(>.av-photo){padding:0}
/* Sininho e menu da conta, no canto direito da barra superior */
.tb-account{position:relative;display:flex;align-items:center;gap:8px;flex:none;margin-left:12px}
body:is(.capacity-view,.consumption-view,.release-view) .topbar>.tb-tour[hidden]+.tb-account{margin-left:auto}
.tb-icon-btn{position:relative;display:flex;align-items:center;justify-content:center;width:38px;height:38px;border-radius:9px;border:1px solid var(--border);background:var(--card);color:var(--text2);cursor:pointer}
.tb-icon-btn svg{width:18px;height:18px}
.tb-icon-btn:hover,.tb-icon-btn[aria-expanded=true]{color:var(--blue);border-color:var(--blue-lt);background:var(--blue-bg)}
.tb-icon-btn:focus-visible,.tb-avatar-btn:focus-visible{outline:2px solid var(--blue);outline-offset:2px}
.tb-badge{position:absolute;top:-5px;right:-5px;min-width:18px;height:18px;padding:0 5px;border-radius:9px;background:var(--red);color:#fff;font-size:10.5px;font-weight:700;display:flex;align-items:center;justify-content:center}
.tb-badge[hidden]{display:none}
.tb-avatar-btn{display:flex;align-items:center;gap:8px;height:38px;padding:0 8px 0 3px;border-radius:9px;border:1px solid var(--border);background:var(--card);color:var(--text);font:inherit;font-size:12.5px;font-weight:600;cursor:pointer}
.tb-avatar-btn:hover,.tb-avatar-btn[aria-expanded=true]{border-color:var(--blue-lt);background:var(--blue-bg)}
.tb-avatar{width:30px;height:30px;border-radius:50%;background:var(--blue-bg2);color:var(--blue);font-size:11.5px;font-weight:700;display:flex;align-items:center;justify-content:center;overflow:hidden;flex:none}
.tb-avatar img{width:100%;height:100%;object-fit:cover}
.tb-avatar.lg{width:42px;height:42px;font-size:14px}
.tb-chevron{width:14px;height:14px;color:var(--text2)}
@media(max-width:640px){.tb-avatar-name,.tb-chevron{display:none}.tb-avatar-btn{padding:0 3px}}
.tb-pop{position:absolute;top:calc(100% + 8px);right:0;z-index:60;background:var(--card);border:1px solid var(--border);border-radius:12px;box-shadow:var(--shadow-md);overflow:hidden}
.tb-pop[hidden]{display:none}
.tb-notifs{width:380px;max-width:calc(100vw - 24px)}
.tb-menu{width:270px;max-width:calc(100vw - 24px)}
.tb-pop-head{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:12px 16px;border-bottom:1px solid var(--border);font-size:13.5px}
.tb-link{border:0;background:none;color:var(--blue);font:inherit;font-size:12px;font-weight:600;cursor:pointer;padding:6px 0}
.tb-link:disabled{color:var(--muted);cursor:default}
.tb-notif-list{max-height:420px;overflow-y:auto}
.tb-notif{display:flex;align-items:flex-start;gap:4px;padding:12px 10px 12px 16px;border-bottom:1px solid var(--border)}
.tb-notif:hover{background:var(--bg)}
.tb-notif.unread{background:var(--blue-bg)}
.tb-notif-main{flex:1;min-width:0;display:flex;gap:10px;text-decoration:none;color:var(--text)}
.tb-notif-toggle{flex:none;width:30px;height:30px;border-radius:8px;border:1px solid transparent;background:none;color:var(--text2);display:flex;align-items:center;justify-content:center;cursor:pointer}
.tb-notif-toggle svg{width:15px;height:15px}
.tb-notif-toggle:hover{border-color:var(--border);background:var(--card);color:var(--blue)}
.tb-notif-toggle:focus-visible{outline:2px solid var(--blue);outline-offset:1px}
.tb-notif .dot{flex:0 0 8px;height:8px;border-radius:50%;margin-top:6px;background:transparent}
.tb-notif.unread .dot{background:var(--blue)}
.tb-notif-body{flex:1;min-width:0;font-size:12.5px;line-height:1.45}
.tb-notif-subject{color:var(--blue)}
.tb-notif-change{display:flex;align-items:center;gap:6px;margin-top:5px;flex-wrap:wrap}
.tb-pill{padding:1px 8px;border-radius:99px;background:var(--bg);color:var(--text2);font-size:11.5px}
.tb-pill.to{background:var(--blue-bg2);color:var(--blue);font-weight:600}
.tb-notif-text{margin-top:3px;color:var(--text2)}
.tb-notif-meta{margin-top:5px;font-size:11px;color:var(--muted)}
.tb-empty{margin:0;padding:24px 16px;text-align:center;color:var(--text2);font-size:12.5px}
.tb-pop-foot{display:block;text-align:center;padding:11px;font-size:12.5px;font-weight:600;color:var(--blue);text-decoration:none}
.tb-pop-foot:hover{background:var(--bg)}
.tb-menu-head{display:flex;gap:12px;align-items:center;padding:14px 16px;border-bottom:1px solid var(--border)}
.tb-menu-head>div{min-width:0}
.tb-menu-name{font-size:13.5px;font-weight:700}
.tb-menu-sub{font-size:11.5px;color:var(--text2);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tb-menu-list{padding:6px 0;display:flex;flex-direction:column}
.tb-menu-list a,.tb-menu-list button,.tb-menu-foot button{display:flex;align-items:center;gap:10px;width:100%;padding:10px 16px;border:0;background:none;color:var(--text);font:inherit;font-size:13px;font-weight:500;text-align:left;text-decoration:none;cursor:pointer}
.tb-menu-list a:hover,.tb-menu-list button:hover,.tb-menu-foot button:hover{background:var(--blue-bg);color:var(--blue)}
.tb-menu-list svg,.tb-menu-foot svg{width:18px;height:18px;flex:none;color:var(--text2)}
.tb-menu-foot{margin:0;border-top:1px solid var(--border);padding:6px 0}
.tb-menu-foot button{color:var(--red);font-weight:600}
.tb-menu-foot button svg{color:var(--red)}
/* Grupo recolhível do menu (Gerenciamento Ágil): título com seta e itens recuados */
.nav-group-toggle .nav-chevron{width:16px;height:16px;margin-left:auto;transition:transform .15s}
.nav-group.open>.nav-group-toggle .nav-chevron{transform:rotate(180deg)}
.nav-group.has-active>.nav-group-toggle{color:var(--blue);font-weight:600}
.nav-sub[hidden]{display:none}
.nav-sub .nav-item{padding-left:34px;font-size:12.5px}
.nav-sub .nav-item svg{width:18px;height:18px}
.nav-group-label{font-size:10px;font-weight:600;color:var(--muted);letter-spacing:.12em;text-transform:uppercase;padding:14px 18px 4px}
.sidebar-footer{padding:6px 0 10px;border-top:1px solid var(--border)}
.sidebar-footer form{margin:0}
.apk-download{text-decoration:none}
/* Dentro do app instalado o link de download não faz sentido. */
@media(display-mode:standalone){.apk-download{display:none}}
/* Botão de tema: mostra a opção para a qual a pessoa vai trocar. */
.theme-icon-light,.theme-label-light,[data-theme=dark] .theme-icon-dark,[data-theme=dark] .theme-label-dark{display:none}
[data-theme=dark] .theme-icon-light{display:block}
[data-theme=dark] .theme-label-light{display:inline}
.sidebar-version{padding:6px 20px 0;font-size:10px;color:var(--muted);font-family:'DM Mono',monospace;white-space:nowrap}

/* OVERLAY */
.sidebar-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:49}
.sidebar-overlay.open{display:block}

/* MAIN */
.main{min-height:100vh;display:flex;flex-direction:column;transition:margin-left .25s}
.topbar{background:var(--card);border-bottom:1px solid var(--border);height:var(--topbar-h);display:flex;align-items:center;gap:12px;padding:0 20px;position:sticky;top:0;z-index:40;box-shadow:var(--shadow)}
.hamburger{display:flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:7px;cursor:pointer;color:var(--text2);border:1px solid var(--border);background:transparent;transition:all .15s;flex-shrink:0}
.hamburger:hover{background:var(--blue-bg);color:var(--blue);border-color:var(--blue-lt)}
.hamburger svg{width:16px;height:16px}
.topbar-title{font-size:14px;font-weight:700;letter-spacing:-.02em}
.topbar-sub{font-size:11px;color:var(--muted);margin-top:1px;font-weight:400}
.topbar-right{margin-left:auto;font-size:11px;color:var(--muted);font-family:'DM Mono',monospace}

@media(min-width:1024px){
  /* Menu sempre recolhido em ícones; expande sobre o conteúdo no hover/teclado e recolhe ao abrir uma página (.suppressed). */
  .sidebar{transform:translateX(0);width:var(--sidebar-rail-w);transition:width .18s ease,box-shadow .18s ease}
  .sidebar:is(:hover,:has(:focus-visible)):not(.suppressed){width:var(--sidebar-w);box-shadow:var(--shadow-md);transition-delay:.12s}
  .sidebar:is(:not(:hover):not(:has(:focus-visible)),.suppressed) :is(.logo-text span,.nav-label,.sidebar-version){display:none}
  .sidebar:is(:not(:hover):not(:has(:focus-visible)),.suppressed) .nav-sub .nav-item{padding-left:20px}
  .sidebar:is(:not(:hover):not(:has(:focus-visible)),.suppressed) .sidebar-logo{padding:0 10px}
  .sidebar:is(:not(:hover):not(:has(:focus-visible)),.suppressed) .sidebar-brand-image{width:44px}
  .main{margin-left:var(--sidebar-rail-w)}
  .hamburger{display:none}
  .sidebar-close{display:none}
  .sidebar-overlay{display:none !important}
}

/* CONTENT */
.content{padding:24px 20px 60px;flex:1}
@media(min-width:768px){.content{padding:28px 28px 60px}}
@media(min-width:1200px){.content{padding:32px 36px 60px}}

/* SECTION LABEL */
.sec{display:flex;align-items:center;gap:10px;margin-bottom:14px;margin-top:32px}
.sec:first-child{margin-top:0}
.sec-label{font-size:10px;font-weight:600;color:var(--blue);letter-spacing:.15em;text-transform:uppercase;white-space:nowrap}
.sec-line{flex:1;height:1px;background:var(--border)}

/* KPI GRID */
.kpi-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:10px;margin-bottom:4px}
.kpi{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:16px 16px 14px;position:relative;overflow:hidden;box-shadow:var(--shadow);transition:box-shadow .2s,transform .18s;cursor:default}
.kpi:hover{box-shadow:var(--shadow-md);transform:translateY(-1px)}
.kpi-accent{position:absolute;top:0;left:0;right:0;height:3px}
.kpi.green .kpi-accent{background:var(--green)}
.kpi.red .kpi-accent{background:var(--red)}
.kpi.blue .kpi-accent{background:var(--blue)}
.kpi.neutral .kpi-accent{background:var(--muted)}
.kpi.yellow .kpi-accent{background:var(--yellow)}
.kpi-label{font-size:10px;font-weight:600;color:var(--muted);letter-spacing:.08em;text-transform:uppercase;margin-bottom:8px;padding-top:4px}
.kpi-val{font-size:26px;font-weight:700;letter-spacing:-.03em;line-height:1;margin-bottom:5px}
.kpi.green .kpi-val{color:var(--text)}
.kpi.red .kpi-val{color:var(--red)}
.kpi.blue .kpi-val{color:var(--blue)}
.kpi.neutral .kpi-val{color:var(--text)}
.kpi-sub{font-size:11px;color:var(--text2);margin-bottom:8px;line-height:1.4}
.kpi-trend{display:inline-flex;align-items:center;gap:3px;font-size:10.5px;font-weight:600;padding:2px 7px;border-radius:100px;font-family:'DM Mono',monospace}
.trend-good{background:var(--green-bg);color:var(--green);border:1px solid var(--green-bd)}
.trend-bad{background:var(--red-bg);color:var(--red);border:1px solid var(--red-bd)}
.trend-neutral{background:#f8fafc;color:var(--muted);border:1px solid var(--border)}
.kpi-meta{font-size:10px;color:var(--muted);margin-top:5px}
.kpi-breakdown{display:flex;gap:6px;margin-top:6px;flex-wrap:wrap}
.kpi.kpi-clickable{cursor:pointer}
.kpi.kpi-clickable:focus-visible{outline:2px solid var(--blue);outline-offset:2px}
.kpi-tip{position:fixed;z-index:60;max-width:300px;padding:10px 12px;border-radius:8px;background:var(--text);color:#fff;font-size:11.5px;line-height:1.45;box-shadow:var(--shadow-md);pointer-events:none}
.kpi-tip[hidden]{display:none}
.kpi-tip-crit{margin-top:6px;color:#cbd5e1}
.kpi-tip-hint{margin-top:6px;font-size:10.5px;color:var(--muted)}
.kpi-modal{width:min(1000px,calc(100vw - 32px));max-height:calc(100vh - 64px);margin:auto;padding:0;border:1px solid var(--border);border-radius:12px;background:var(--card);color:var(--text);box-shadow:var(--shadow-md)}
.kpi-modal[open]{display:flex;flex-direction:column}
.kpi-modal::backdrop{background:rgba(0,0,0,.45)}
.kpi-modal-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:16px 18px;border-bottom:1px solid var(--border)}
.kpi-modal-title{font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px}
.kpi-modal-sub{font-size:11.5px;color:var(--text2);margin-top:4px;line-height:1.4}
.kpi-modal-close{flex:none;border:0;background:var(--bg);color:var(--text2);width:30px;height:30px;border-radius:8px;cursor:pointer;font-size:14px}
.kpi-modal-close:hover{background:var(--border)}
.kpi-modal-body{overflow:auto}
.kpi-modal-body a{color:var(--blue);text-decoration:none}
.kpi-modal-body a:hover{text-decoration:underline}
.kpi-bd-item{font-size:10px;padding:1px 6px;border-radius:4px;font-weight:600}
.raw-link{border:0;background:none;padding:0;font:inherit;color:var(--text);cursor:pointer;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-align:left}
.raw-link:hover{color:var(--blue);text-decoration:underline}
.msel{position:relative}
.msel>summary{list-style:none;font-size:12px;background:var(--bg);border:1px solid var(--border);border-radius:7px;padding:5px 26px 5px 9px;color:var(--text);cursor:pointer;white-space:nowrap;max-width:240px;overflow:hidden;text-overflow:ellipsis;position:relative}
.msel>summary::-webkit-details-marker{display:none}
.msel>summary::after{content:'▾';position:absolute;right:9px;color:var(--text2);font-size:10px}
.msel.on>summary{border-color:var(--blue);color:var(--blue);background:var(--blue-bg)}
.msel-pop{position:absolute;z-index:20;top:calc(100% + 5px);left:0;width:250px;background:var(--card);border:1px solid var(--border);border-radius:9px;box-shadow:var(--shadow-md);padding:8px}
.msel-pop input[type=search]{width:100%;font-size:12px;padding:6px 8px;border:1px solid var(--border);border-radius:6px;background:var(--bg);color:var(--text);outline:none;margin-bottom:6px}
.msel-list{max-height:260px;overflow:auto}
.msel-list label{display:flex;align-items:center;gap:8px;padding:6px 7px;border-radius:6px;font-size:12px;cursor:pointer}
.msel-list label:hover{background:var(--bg)}
.msel-list input{accent-color:var(--blue)}
.msel-foot{display:flex;justify-content:space-between;margin-top:6px;padding-top:6px;border-top:1px solid var(--border)}
.msel-foot button,.raw-clear{border:0;background:none;font:inherit;font-size:11.5px;font-weight:600;color:var(--blue);cursor:pointer;padding:3px 4px}

/* CHART GRID */
.g2{display:grid;grid-template-columns:1fr;gap:12px;margin-bottom:4px}
.g3{display:grid;grid-template-columns:1fr;gap:12px;margin-bottom:4px}
@media(min-width:700px){.g2{grid-template-columns:1fr 1fr}.g3{grid-template-columns:1fr 1fr}}
@media(min-width:1100px){.g3{grid-template-columns:1fr 1fr 1fr}}

/* CARD */
.card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:18px 18px 14px;box-shadow:var(--shadow);transition:box-shadow .2s}
.card:hover{box-shadow:var(--shadow-md)}
.card-head{margin-bottom:14px}
.card-head-row{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;flex-wrap:wrap}
.g2>.card.full{grid-column:1/-1}
.card-title{font-size:12.5px;font-weight:700;color:var(--text);letter-spacing:-.01em}
.card-sub{font-size:11px;color:var(--muted);margin-top:3px}
.cw{position:relative}
.h160{height:160px}.h200{height:200px}.h220{height:220px}.h260{height:260px}

/* TABLE */
.tcard{background:var(--card);border:1px solid var(--border);border-radius:12px;overflow:hidden;box-shadow:var(--shadow)}
.tbar{padding:14px 18px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.tbar-title{font-size:12.5px;font-weight:700;color:var(--text)}
.tcnt{font-size:11px;color:var(--muted);background:var(--bg);border:1px solid var(--border);padding:2px 8px;border-radius:100px;font-family:'DM Mono',monospace}
.tfilters{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto}
.tfbtn{font-size:11px;font-weight:600;padding:4px 10px;border-radius:6px;border:1px solid var(--border);background:var(--card);color:var(--text2);cursor:pointer;transition:all .14s}
.tfbtn:hover{border-color:var(--blue);color:var(--blue);background:var(--blue-bg)}
.tfbtn.active{border-color:var(--blue);color:var(--blue);background:var(--blue-bg)}
.tsrch{font-size:12px;background:var(--bg);border:1px solid var(--border);border-radius:7px;padding:6px 12px;color:var(--text);width:200px;outline:none;transition:border-color .15s}
.tsrch:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(29,110,245,.08)}
.tscroll{overflow-x:auto}
table{width:100%;border-collapse:collapse}
thead th{font-size:10px;font-weight:600;color:var(--muted);text-align:left;padding:9px 16px;letter-spacing:.08em;text-transform:uppercase;background:var(--bg);border-bottom:1px solid var(--border);white-space:nowrap;cursor:pointer;user-select:none}
thead th:hover{color:var(--blue)}
tbody tr{border-bottom:1px solid var(--border);transition:background .1s}
tbody tr:last-child{border-bottom:none}
tbody tr:hover{background:#f8f9ff}
tbody td{padding:9px 16px;font-size:12px;color:var(--text);max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
td.cm{color:var(--text2);font-family:'DM Mono',monospace;font-size:11px}
.tfoot{padding:10px 18px;border-top:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;background:var(--bg)}
.pgr{font-size:11px;color:var(--muted);font-family:'DM Mono',monospace}
.pbtns{display:flex;gap:6px}
.pbtn{font-size:11px;font-weight:600;padding:5px 12px;border:1px solid var(--border);border-radius:7px;background:var(--card);color:var(--text2);cursor:pointer;transition:all .14s}
.pbtn:hover:not(:disabled){border-color:var(--blue);color:var(--blue);background:var(--blue-bg)}
.pbtn:disabled{opacity:.35;cursor:default}

/* BADGES */
.b{display:inline-flex;align-items:center;padding:2px 7px;border-radius:5px;font-size:10px;font-weight:600;white-space:nowrap;letter-spacing:.02em}
.bd{background:var(--green-bg);color:var(--green);border:1px solid var(--green-bd)}
.bw{background:var(--blue-bg);color:var(--blue);border:1px solid var(--blue-bg2)}
.bn{background:var(--yel-bg);color:var(--yellow);border:1px solid var(--yel-bd)}
.bs{background:var(--red-bg);color:var(--red);border:1px solid var(--red-bd)}
.bq{background:#faf5ff;color:var(--purple);border:1px solid #e9d5ff}
.bo{background:#f8fafc;color:var(--text2);border:1px solid var(--border)}
.bep{background:#fff7ed;color:#c2410c;border:1px solid #fed7aa}
.bbug{background:var(--red-bg);color:var(--red);border:1px solid var(--red-bd)}
.bval{background:var(--green-bg);color:var(--green);border:1px solid var(--green-bd)}

/* MISC */
.nd{text-align:center;padding:40px;color:var(--muted);font-size:12px}
.page{display:none}.page.active{display:block}
.dev-hdr{display:flex;align-items:center;gap:14px;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:18px 22px;margin-bottom:12px;box-shadow:var(--shadow)}
.dev-av{width:44px;height:44px;border-radius:10px;background:linear-gradient(135deg,var(--blue),var(--purple));display:flex;align-items:center;justify-content:center;font-size:16px;font-weight:700;color:#fff;flex-shrink:0;letter-spacing:-.02em}
.dev-name{font-size:15px;font-weight:700;letter-spacing:-.02em}
.dev-meta{font-size:11px;color:var(--muted);margin-top:2px}
.filter-bar{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:14px 18px;margin-bottom:12px;box-shadow:var(--shadow);display:flex;flex-wrap:wrap;align-items:flex-end;gap:12px}
.fgroup{display:flex;flex-direction:column;gap:4px}
.flabel{font-size:10px;font-weight:600;color:var(--muted);letter-spacing:.08em;text-transform:uppercase}
.fsel{font-size:12.5px;background:var(--bg);border:1px solid var(--border);border-radius:7px;padding:6px 10px;color:var(--text);outline:none;cursor:pointer;min-width:190px;transition:border-color .15s}
.fsel:focus{border-color:var(--blue)}
.fclear{display:flex;align-items:center;gap:5px;padding:6px 12px;border-radius:7px;cursor:pointer;font-size:11.5px;font-weight:600;color:var(--red);background:var(--red-bg);border:1px solid var(--red-bd);transition:all .15s;align-self:flex-end}
.fclear:hover{background:#fee2e2}
.fclear svg{width:12px;height:12px}
.epic-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:18px 20px;box-shadow:var(--shadow);transition:box-shadow .2s,transform .18s}
.epic-card:hover{box-shadow:var(--shadow-md);transform:translateY(-1px)}
.epic-name{font-size:13px;font-weight:700;letter-spacing:-.01em;margin-bottom:12px;display:flex;align-items:center;gap:8px}
.epic-status{display:inline-flex;align-items:center;padding:2px 8px;border-radius:100px;font-size:10px;font-weight:600}
.epic-done{background:var(--green-bg);color:var(--green);border:1px solid var(--green-bd)}
.epic-wip{background:var(--blue-bg);color:var(--blue);border:1px solid var(--blue-bg2)}
.epic-stats{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.epic-stat{background:var(--bg);border-radius:8px;padding:10px 12px}
.epic-stat-val{font-size:18px;font-weight:700;letter-spacing:-.02em;color:var(--text)}
.epic-stat-lbl{font-size:10px;color:var(--muted);margin-top:2px;font-weight:500}
.epics-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px;margin-bottom:4px}
.settings-card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:22px;box-shadow:var(--shadow);max-width:900px;margin-bottom:14px}
.settings-card h2{font-size:15px;margin-bottom:7px}
.settings-card p{font-size:12px;color:var(--text2);line-height:1.55;margin-bottom:15px}
.settings-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:13px;margin:14px 0}
.settings-field{display:flex;flex-direction:column;gap:5px;font-size:11px;font-weight:600;color:var(--text2)}
.settings-field input,.settings-field select,.settings-field textarea{width:100%;padding:9px 11px;border:1px solid var(--border);border-radius:7px;background:#fff;color:var(--text);font:inherit;font-size:12px}
.settings-actions{display:flex;gap:9px;flex-wrap:wrap;margin-top:17px}
.settings-actions button{padding:9px 14px;border:1px solid var(--blue);border-radius:7px;background:var(--blue);color:#fff;font-size:12px;font-weight:600;cursor:pointer}
.settings-actions button.secondary{background:#fff;color:var(--blue)}
.settings-actions button:disabled{opacity:.55;cursor:wait}
.empty-state{grid-column:1/-1;padding:28px;border:1px dashed var(--border);border-radius:12px;background:var(--card);color:var(--text2);font-size:13px;text-align:center}
.settings-message{font-size:12px;line-height:1.5;color:var(--text2);margin:10px 0}
.settings-message.error{color:var(--red)}
.settings-message.success{color:var(--green)}
 </style>
<link rel="stylesheet" href="{{ URL::versioned('bombeiro.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('sprint-panel.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('panel-carousel.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('capacity.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('forecast.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('consumption.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('teams.css') }}">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/driver.js@1.3.1/dist/driver.css">
<link rel="stylesheet" href="{{ URL::versioned('tour.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('release.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('control-tower.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('kpi-table.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('burndown.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('planning.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('ceremony.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('daily.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('retro.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('review.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('okrs.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('scrum-indicators.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('users.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('item-detail.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('new-ticket.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('task-views.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('kanban.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('sprint-list.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('board-cells.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('move-board.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('board-automations.css') }}">
<link rel="stylesheet" href="{{ URL::versioned('responsive.css') }}">
{{-- Gerado por php artisan theme:dark a partir dos estilos acima; fica por último para valer sobre eles. --}}
<link rel="stylesheet" href="{{ URL::versioned('dark-theme.css') }}">
</head>
<body>
<aside class="sidebar" id="sidebar" onmouseleave="this.classList.remove('suppressed')" onkeydown="this.classList.remove('suppressed')">
  <div class="sidebar-logo">
    <div class="logo-text"><img src="{{ asset('yuv-logo.png') }}" alt="YUV" class="sidebar-brand-image"><span>sprint metrics</span></div>
    <button type="button" class="sidebar-close" onclick="dismissSidebar()" aria-label="Fechar menu lateral">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
    </button>
  </div>
  <nav class="sidebar-nav">
    @can('access-screen', 'control-tower')
    <button type="button" class="nav-item" onclick="navigate('control-tower')" id="nav-control-tower">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2v3M5 5l2 2M19 5l-2 2"/><circle cx="12" cy="12" r="4"/><path d="M8 21h8M12 16v5"/></svg>
      <span class="nav-label">Torre de controle</span>
      <span class="nav-badge" id="tower-badge" hidden></span>
    </button>
    @endcan
    @can('access-screen', 'burndown')
    <button type="button" class="nav-item" onclick="navigate('burndown')" id="nav-burndown">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="M7 6l4 5 3-2 5 7"/></svg>
      <span class="nav-label">Burndown</span>
    </button>
    @endcan
    @can('access-screen', 'dashboard')
    <button type="button" class="nav-item active" onclick="navigate('dashboard')" id="nav-dashboard" aria-current="page">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
      <span class="nav-label">Dashboard</span>
    </button>
    @endcan
    @php($agileScreens = ['sprint', 'planning', 'daily-scrum', 'sprint-review', 'sprint-retrospective', 'okrs', 'scrum-indicators'])
    @if(collect($agileScreens)->contains(fn ($screen) => auth()->user()->can('access-screen', $screen)))
    {{-- Gerenciamento Ágil: os eventos do Scrum num grupo recolhível; abre sozinho quando a tela aberta é dele. --}}
    <div class="nav-group" id="nav-group-agile" data-screens="{{ implode(',', $agileScreens) }}">
      <button type="button" class="nav-item nav-group-toggle" aria-expanded="false" aria-controls="nav-agile-items" onclick="toggleNavGroup(this.parentElement)">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12a9 9 0 1 1-3-6.7"/><path d="M21 4v5h-5"/><path d="M12 8v4l3 2"/></svg>
        <span class="nav-label">Gerenciamento Ágil</span>
        <svg class="nav-chevron nav-label" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
      </button>
      <div class="nav-sub" id="nav-agile-items" hidden>
        @can('access-screen', 'sprint')
        <button type="button" class="nav-item" onclick="navigate('sprint')" id="nav-sprint">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
          <span class="nav-label">Sprints</span>
        </button>
        @endcan
        @can('access-screen', 'planning')
        <button type="button" class="nav-item" onclick="navigate('planning')" id="nav-planning">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="6" width="11" height="15" rx="2"/><path d="M8 6V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-7"/><path d="M7.5 11v5M5 13.5h5"/></svg>
          <span class="nav-label">Sprint Planning</span>
        </button>
        @endcan
        @can('access-screen', 'daily-scrum')
        <button type="button" class="nav-item" onclick="navigate('daily-scrum')" id="nav-daily-scrum">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2 2M9 2h6"/></svg>
          <span class="nav-label">Daily Scrum</span>
        </button>
        @endcan
        @can('access-screen', 'sprint-review')
        <button type="button" class="nav-item" onclick="navigate('sprint-review')" id="nav-sprint-review">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4M7 12l3-3 2 2 4-4"/></svg>
          <span class="nav-label">Sprint Review</span>
        </button>
        @endcan
        @can('access-screen', 'sprint-retrospective')
        <button type="button" class="nav-item" onclick="navigate('sprint-retrospective')" id="nav-sprint-retrospective">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/><path d="M9 12l2 2 4-4"/></svg>
          <span class="nav-label">Sprint Retrospective</span>
        </button>
        @endcan
        @can('access-screen', 'okrs')
        <button type="button" class="nav-item" onclick="navigate('okrs')" id="nav-okrs">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.5"/></svg>
          <span class="nav-label">OKRs</span>
        </button>
        @endcan
        @can('access-screen', 'scrum-indicators')
        <button type="button" class="nav-item" onclick="navigate('scrum-indicators')" id="nav-scrum-indicators">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 6-7"/><path d="M16 7h4v4"/></svg>
          <span class="nav-label">Indicadores Scrum</span>
        </button>
        @endcan
      </div>
    </div>
    @endif
    @can('access-screen', 'epicos')
    <button type="button" class="nav-item" onclick="navigate('epicos')" id="nav-epicos">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3h7v7H3z"/><path d="M14 3h7v7h-7z"/><path d="M14 14h7v7h-7z"/><path d="M3 14h7v7H3z"/></svg>
      <span class="nav-label">Épicos</span>
    </button>
    @endcan
    @can('access-screen', 'time')
    <button type="button" class="nav-item" onclick="navigate('time')" id="nav-time">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
      <span class="nav-label">Time</span>
    </button>
    @endcan
    @can('access-screen', 'raw')
    <button type="button" class="nav-item" onclick="navigate('raw')" id="nav-raw">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M3 15h18M9 3v18"/></svg>
      <span class="nav-label">Tarefas</span>
    </button>
    @endcan
    @can('access-screen', 'bombeiro')
    <button type="button" class="nav-item" onclick="navigate('bombeiro')" id="nav-bombeiro">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3c2 3 2 5 0 7 3-1 5 2 5 5a5 5 0 0 1-10 0c0-2 1-4 3-6 0 2 1 3 2 3"/><path d="M12 21a5 5 0 0 0 5-5"/></svg>
      <span class="nav-label">Painel do Bombeiro</span>
    </button>
    @endcan
    @can('access-screen', 'sprint-panel')
    <button type="button" class="nav-item" onclick="navigate('sprint-panel')" id="nav-sprint-panel">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 10v10m6-10v10"/></svg>
      <span class="nav-label">Painel da Sprint</span>
    </button>
    @endcan
    @can('access-screen', 'carousel')
    <button type="button" class="nav-item" onclick="navigate('carousel')" id="nav-carousel">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m9 8 7 4-7 4V8Z"/></svg>
      <span class="nav-label">Apresentação dos Painéis</span>
    </button>
    @endcan
    @can('access-screen', 'capacity')
    <button type="button" class="nav-item" onclick="navigate('capacity')" id="nav-capacity">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 20h18M6 17V9m6 8V4m6 13v-6"/><circle cx="6" cy="7" r="1"/><circle cx="12" cy="2" r="1"/><circle cx="18" cy="9" r="1"/></svg>
      <span class="nav-label">Capacity</span>
    </button>
    @endcan
    @can('access-screen', 'forecast')
    <button type="button" class="nav-item" onclick="navigate('forecast')" id="nav-forecast">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18M6 15l5-6 4 3 6-8"/></svg>
      <span class="nav-label">Previsibilidade</span>
    </button>
    @endcan
    @can('access-screen', 'consumption')
    <button type="button" class="nav-item" onclick="navigate('consumption')" id="nav-consumption">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M12 6v6l4 2"/></svg>
      <span class="nav-label">Consumo de horas</span>
    </button>
    @endcan
    @can('access-screen', 'release')
    <button type="button" class="nav-item" onclick="navigate('release')" id="nav-release">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 3h9l4 4v14H6zM14 3v5h5M9 12h7M9 16h7"/></svg>
      <span class="nav-label">Release da sprint</span>
    </button>
    @endcan
    @can('access-screen', 'users')
    <button type="button" class="nav-item" onclick="navigate('users')" id="nav-users">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="7" r="4"/><path d="M2 21v-2a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v2"/><path d="M19 8v6M16 11h6"/></svg>
      <span class="nav-label">Usuários</span>
    </button>
    @endcan
    @can('access-screen', 'settings')
    <button type="button" class="nav-item" onclick="navigate('settings')" id="nav-settings">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/></svg>
      <span class="nav-label">Configurações</span>
    </button>
    @endcan
  </nav>
  {{-- Tour, Ferramentas de IA, tema, app Android e Sair ficam no menu da conta, no canto superior direito. --}}
  <div class="sidebar-footer">
    <div class="sidebar-version">Yuv Sprint Metrics v4</div>
  </div>
</aside>
<div class="sidebar-overlay" id="overlay" onclick="dismissSidebar()"></div>
<div class="main">
  <div class="topbar">
    <button type="button" class="hamburger" onclick="openSidebar()" aria-label="Abrir menu lateral">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
    </button>
    <div class="topbar-heading"><div class="topbar-title" id="tb-title">Dashboard</div><div class="topbar-sub" id="tb-sub">aguardando dados do {{ config('metrics.tasks_source') === 'metrics' ? 'Metrics' : 'Monday' }}</div></div>
    <div class="tb-hours" id="tb-hours" role="group" aria-label="Horas da sprint: previsto e registrado contra a capacidade" hidden></div>
    <div class="topbar-right" id="tb-right"></div>
    {{-- Tour guiado da tela aberta (public/screen-tours.js); o "Tour das novidades" continua no menu lateral. --}}
    <button type="button" class="tb-tour" id="tb-tour" onclick="Tour.startScreen()" title="Tour guiado desta tela" aria-label="Tour guiado desta tela" hidden>
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>
      <span>Tour</span>
    </button>
    @php($me = auth()->user())
    {{-- Sininho e menu da conta (public/account-menu.js). --}}
    <div class="tb-account">
      <button type="button" class="tb-icon-btn" id="tb-bell" aria-haspopup="true" aria-expanded="false" aria-controls="tb-notifs" aria-label="Notificações">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>
        <span class="tb-badge" id="tb-badge" hidden>0</span>
      </button>
      <section class="tb-pop tb-notifs" id="tb-notifs" aria-label="Notificações" hidden>
        <div class="tb-pop-head"><strong>Notificações</strong><button type="button" class="tb-link" id="tb-read-all">Marcar todas como lidas</button></div>
        <div class="tb-notif-list" id="tb-notif-list"><p class="tb-empty">Carregando…</p></div>
        <a class="tb-pop-foot" href="{{ route('notifications.index') }}">Ver todas as notificações</a>
      </section>
      <button type="button" class="tb-avatar-btn" id="tb-avatar-btn" aria-haspopup="true" aria-expanded="false" aria-controls="tb-menu" aria-label="Menu da conta">
        <span class="tb-avatar">@if ($me->avatarUrl())<img src="{{ $me->avatarUrl() }}" alt="">@else{{ $me->initials() }}@endif</span>
        <span class="tb-avatar-name">{{ \Illuminate\Support\Str::before($me->name, ' ') }}</span>
        <svg class="tb-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
      </button>
      <section class="tb-pop tb-menu" id="tb-menu" aria-label="Menu da conta" hidden>
        <div class="tb-menu-head">
          <span class="tb-avatar lg">@if ($me->avatarUrl())<img src="{{ $me->avatarUrl() }}" alt="">@else{{ $me->initials() }}@endif</span>
          <div><div class="tb-menu-name">{{ $me->name }}</div><div class="tb-menu-sub">{{ $me->job_title ? $me->job_title.' · ' : '' }}{{ $me->email }}</div></div>
        </div>
        <nav class="tb-menu-list">
          <a href="{{ route('profile.show') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>Meu perfil</a>
          <a href="{{ route('notifications.preferences') }}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/></svg>Preferências de notificação</a>
          <a href="{{ route('profile.show') }}#senha"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>Alterar senha</a>
          @if ($me->canUseMcp())
          <a href="{{ route('mcp.connections') }}" id="mcp-connections-link"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 3v3M12 18v3M3 12h3M18 12h3"/><rect x="7" y="7" width="10" height="10" rx="2"/><path d="M10 11h4M10 14h2"/></svg>Ferramentas de IA conectadas</a>
          @endif
          <button type="button" id="tour-button" onclick="AccountMenu.close();Tour.start()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m16.2 7.8-2.1 6.3-6.3 2.1 2.1-6.3z"/></svg>Tour das novidades</button>
          @if (file_exists(public_path('downloads/yuv-sprint-metrics.apk')))
          <a class="apk-download" href="{{ URL::versioned('downloads/yuv-sprint-metrics.apk') }}" download="yuv-sprint-metrics.apk"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M12 7v7m-3-3 3 3 3-3M10 18h4"/></svg>Baixar app Android</a>
          @endif
          <button type="button" class="theme-toggle" onclick="Theme.toggle()" aria-pressed="{{ $me->theme === App\Theme::Dark ? 'true' : 'false' }}">
            <svg class="theme-icon-dark" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
            <svg class="theme-icon-light" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
            <span class="theme-label-dark">Tema escuro</span><span class="theme-label-light">Tema claro</span>
          </button>
        </nav>
        <form method="post" action="/logout" class="tb-menu-foot">@csrf<button type="submit"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>Sair</button></form>
      </section>
    </div>
  </div>
  <div class="content">

    <!-- DASHBOARD -->
    <div class="page active" id="page-dashboard">
      <p class="empty-state" data-indicators-empty role="status" hidden>Nenhuma tarefa vinculada a sprint nesta consulta. Os indicadores aparecerão quando houver dados.</p>
      <div data-indicators-content>
      <div class="sec"><span class="sec-label">indicadores gerais</span><div class="sec-line"></div></div>
      <div class="kpi-grid" id="dash-kpis"></div>
      <div class="sec"><span class="sec-label">entrega</span><div class="sec-line"></div></div>
      <div class="g2">
        <div class="card"><div class="card-head"><div class="card-title">Taxa de Conclusão por Sprint</div><div class="card-sub">% implementados · meta &gt;90%</div></div><div class="cw h200"><canvas id="cConclusion"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Volume por Sprint</div><div class="card-sub">planejados, não planejados e suporte · ao lado, quantos vieram de sprints anteriores</div></div><div class="cw h200"><canvas id="cVolume"></canvas></div></div>
        <div class="card full"><div class="card-head card-head-row">
            <div><div class="card-title">Volume por Sprint em horas</div><div class="card-sub" id="volume-hours-sub"></div></div>
            <div class="raw-views" id="volume-hours-kind" role="group" aria-label="Horas do gráfico">
              <button type="button" data-kind="RealH" aria-pressed="true" onclick="chooseVolumeHours('RealH')">Reais</button>
              <button type="button" data-kind="EstH" aria-pressed="false" onclick="chooseVolumeHours('EstH')">Estimadas</button>
            </div>
          </div><div class="cw h220"><canvas id="cVolumeHours"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Taxa de Arrastamento</div><div class="card-sub">itens carregados de sprints anteriores · meta &lt;25%</div></div><div class="cw h200"><canvas id="cDrag"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Cobertura de Estimativa</div><div class="card-sub">% itens com estimativa preenchida · meta &gt;90%</div></div><div class="cw h200"><canvas id="cAdher"></canvas></div></div>
      </div>
      <div class="sec"><span class="sec-label">qualidade</span><div class="sec-line"></div></div>
      <div class="g3">
        <div class="card"><div class="card-head"><div class="card-title">Retrabalho por Sprint</div><div class="card-sub">% · meta &lt;10%</div></div><div class="cw h200"><canvas id="cRework"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Bugs em Produção</div><div class="card-sub">por sprint · meta = 0</div></div><div class="cw h200"><canvas id="cBugs"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Melhorias</div><div class="card-sub">melhorias entregues</div></div><div class="cw h200"><canvas id="cValor"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Índice de Escopo Limpo</div><div class="card-sub">planejados ÷ total, sem suporte · meta &gt;60%</div></div><div class="cw h200"><canvas id="cClean"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Carga de Épicos por Sprint</div><div class="card-sub">% tasks vinculadas a épicos</div></div><div class="cw h200"><canvas id="cEpicLoad"></canvas></div></div>
      </div>
      <div class="sec"><span class="sec-label">composição</span><div class="sec-line"></div></div>
      <div class="g2">
        <div class="card"><div class="card-head"><div class="card-title">Distribuição por Tipo</div><div class="card-sub">todos os sprints</div></div><div class="cw h220"><canvas id="cType"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Breakup de Qualidade</div><div class="card-sub">limpos vs retrabalho vs bug vs ambos</div></div><div class="cw h220"><canvas id="cQuality"></canvas></div></div>
      </div>
      </div>
    </div>

    <!-- SPRINT -->
    <div class="page" id="page-sprint" data-tasks-source="{{ config('metrics.tasks_source', 'monday') }}">
      <div id="sprint-list" class="sprint-list" hidden></div>
      <div data-sprint-detail>
      <div class="filter-bar sl-detail-bar">
        <button type="button" class="sl-back" data-sprint-list-back onclick="navigate('sprint')">← Voltar para a lista</button>
      </div>
      <p class="empty-state" data-indicators-empty role="status" hidden>Nenhuma tarefa disponível para esta sprint na consulta atual.</p>
      <div data-indicators-content>
      <div class="filter-bar">
        <div class="fgroup">
          <label class="flabel" for="sprintSel">Sprint</label>
          <select id="sprintSel" onchange="navigate('sprint',Number(this.value))" class="fsel" aria-label="Selecionar sprint"></select>
        </div>
      </div>
      <div class="sec"><span class="sec-label">indicadores da sprint</span><div class="sec-line"></div></div>
      <div class="kpi-grid" id="sprint-kpis"></div>
      <div class="sec"><span class="sec-label">composição</span><div class="sec-line"></div></div>
      <div class="g2">
        <div class="card"><div class="card-head"><div class="card-title">Por Status</div><div class="card-sub">distribuição dos itens</div></div><div class="cw h220"><canvas id="sStatus"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Por Tipo</div><div class="card-sub">categorias de trabalho</div></div><div class="cw h220"><canvas id="sType"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Por Prioridade</div><div class="card-sub">distribuição crítica → baixa</div></div><div class="cw h220"><canvas id="sPriority"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Planejados vs Não Planejados</div><div class="card-sub">surpresas da sprint</div></div><div class="cw h220"><canvas id="sPlanned"></canvas></div></div>
      </div>
      <div class="sec"><span class="sec-label">épicos na sprint</span><div class="sec-line"></div></div>
      <div class="g2">
        <div class="card"><div class="card-head"><div class="card-title">Itens por Épico</div><div class="card-sub">volume de trabalho por épico nesta sprint</div></div><div class="cw h200"><canvas id="sEpicos"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">Itens por Dev</div><div class="card-sub">total vs implementados</div></div><div class="cw h200"><canvas id="sDev"></canvas></div></div>
      </div>
      <div class="sec"><span class="sec-label">itens da sprint</span><div class="sec-line"></div></div>
      <div class="tcard" id="sprint-table-wrap"></div>
      </div>
      </div>
    </div>

    <!-- ÉPICOS -->
    <div class="page" id="page-epicos">
      <div class="sec"><span class="sec-label">épicos</span><div class="sec-line"></div></div>
      <div class="epics-grid" id="epicos-cards"></div>
      <div class="sec"><span class="sec-label">visão histórica</span><div class="sec-line"></div></div>
      <div class="g2">
        <div class="card"><div class="card-head"><div class="card-title">Horas Investidas por Épico</div><div class="card-sub">horas reais acumuladas</div></div><div class="cw h220"><canvas id="eHours"></canvas></div></div>
        <div class="card"><div class="card-head"><div class="card-title">% das Tasks da Sprint por Épico</div><div class="card-sub">fatia do volume de cada sprint consumida por épico</div></div><div class="cw h220"><canvas id="ePerSprint"></canvas></div></div>
      </div>
      <div class="sec"><span class="sec-label">detalhe</span><div class="sec-line"></div></div>
      <div class="tcard" id="epicos-table-wrap"></div>
    </div>

    <!-- TIME -->
    <div class="page" id="page-time">
      <div class="filter-bar">
        <div class="fgroup">
          <span class="flabel">Desenvolvedor</span>
          <select id="timeDevSel" onchange="renderTime()" class="fsel"><option value="all">Todos os devs</option></select>
        </div>
        <div class="fgroup">
          <span class="flabel">Sprint</span>
          <select id="timeSpSel" onchange="renderTime()" class="fsel"><option value="all">Todas as sprints</option></select>
        </div>
        <div class="fclear" id="timeClear" onclick="clearTimeFilters()" style="display:none">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
          Limpar
        </div>
      </div>
      <div id="time-overview">
        <div class="sec"><span class="sec-label">comparativo do time</span><div class="sec-line"></div></div>
        <div class="g2">
          <div class="card"><div class="card-head"><div class="card-title">Total e Implementados por Dev</div><div class="card-sub">volume vs entrega</div></div><div class="cw h220"><canvas id="tDevItems"></canvas></div></div>
          <div class="card"><div class="card-head"><div class="card-title">Retrabalho por Dev</div><div class="card-sub">% · meta &lt;10%</div></div><div class="cw h220"><canvas id="tDevRework"></canvas></div></div>
          <div class="card"><div class="card-head"><div class="card-title">Cobertura de Estimativa por Dev</div><div class="card-sub">% itens estimados · meta &gt;90%</div></div><div class="cw h220"><canvas id="tDevAdher"></canvas></div></div>
          <div class="card"><div class="card-head"><div class="card-title">Perfil de Trabalho por Dev</div><div class="card-sub">distribuição por tipo</div></div><div class="cw h220"><canvas id="tDevProfile"></canvas></div></div>
          <div class="card"><div class="card-head"><div class="card-title">Horas Registradas por Dev</div><div class="card-sub">por sprint · cap. 60h</div></div><div class="cw h220"><canvas id="tDevHours"></canvas></div></div>
        </div>
      </div>
      <div id="time-individual" style="display:none">
        <div class="dev-hdr" id="dev-header"></div>
        <div class="sec"><span class="sec-label">indicadores individuais</span><div class="sec-line"></div></div>
        <div class="kpi-grid" id="dev-kpis"></div>
        <div id="dev-charts-section">
          <div class="sec"><span class="sec-label">evolução sprint a sprint</span><div class="sec-line"></div></div>
          <div class="g2">
            <div class="card"><div class="card-head"><div class="card-title">Taxa de Conclusão</div><div class="card-sub">% por sprint</div></div><div class="cw h180"><canvas id="tDevConclusion"></canvas></div></div>
            <div class="card"><div class="card-head"><div class="card-title">Volume de Itens</div><div class="card-sub">participou por sprint</div></div><div class="cw h180"><canvas id="tDevVolume"></canvas></div></div>
            <div class="card"><div class="card-head"><div class="card-title">Horas por Sprint</div><div class="card-sub">registradas vs capacidade 60h</div></div><div class="cw h180"><canvas id="tDevHoursEvo"></canvas></div></div>
            <div class="card"><div class="card-head"><div class="card-title">Retrabalho por Sprint</div><div class="card-sub">% por sprint</div></div><div class="cw h180"><canvas id="tDevReworkEvo"></canvas></div></div>
          </div>
          <div class="sec"><span class="sec-label">perfil de trabalho</span><div class="sec-line"></div></div>
          <div class="g3">
            <div class="card"><div class="card-head"><div class="card-title">Por Tipo</div><div class="card-sub">categorias de trabalho</div></div><div class="cw h200"><canvas id="tDevType"></canvas></div></div>
            <div class="card"><div class="card-head"><div class="card-title">Planejado vs Não Planejado</div><div class="card-sub">quanto foi surpresa</div></div><div class="cw h200"><canvas id="tDevPlanned"></canvas></div></div>
            <div class="card"><div class="card-head"><div class="card-title">Por Prioridade</div><div class="card-sub">nível de responsabilidade</div></div><div class="cw h200"><canvas id="tDevPriority"></canvas></div></div>
          </div>
        </div>
        <div class="sec"><span class="sec-label">itens do período</span><div class="sec-line"></div></div>
        <div class="tcard" id="dev-table-wrap"></div>
      </div>
    </div>

    <!-- RAW: com as tasks no Metrics, a tela Tarefas é o quadro completo (kanban.blade.php); com o Monday, a lista abaixo. -->
    @if (config('metrics.tasks_source') === 'metrics')
    @include('kanban')
    @else
    <div class="page" id="page-raw">
      <div class="raw-tabs" id="raw-tabs" role="tablist" aria-label="Listas de tarefas">
        <button type="button" role="tab" data-tab="visao360" aria-selected="false" onclick="chooseRawTab('visao360')">Visão 360° <span class="raw-tab-count" id="raw-tab-count-visao360"></span></button>
        <button type="button" role="tab" data-tab="roadmap" aria-selected="false" onclick="chooseRawTab('roadmap')">Roadmap <span class="raw-tab-count" id="raw-tab-count-roadmap"></span></button>
        <button type="button" role="tab" data-tab="backlog" aria-selected="false" onclick="chooseRawTab('backlog')">Backlog <span class="raw-tab-count" id="raw-tab-count-backlog"></span></button>
        <button type="button" role="tab" data-tab="tarefas" aria-selected="true" onclick="chooseRawTab('tarefas')">Sprint atual <span class="raw-tab-count" id="raw-tab-count-tarefas"></span></button>
        <button type="button" role="tab" data-tab="suporte" aria-selected="false" onclick="chooseRawTab('suporte')">Suporte <span class="raw-tab-count" id="raw-tab-count-suporte"></span></button>
      </div>
      <div class="tcard raw-roadmap" id="raw-roadmap" hidden>
        <div class="raw-roadmap-empty"><strong id="raw-roadmap-title">Roadmap</strong><p id="raw-roadmap-msg"></p></div>
      </div>
      <div class="tcard" id="raw-list-card">
        <div class="tbar">
          <span class="tbar-title" id="raw-title">Tarefas</span>
          <span class="tcnt" id="raw-cnt"></span>
          <button type="button" class="raw-export-btn" id="raw-export" hidden onclick="exportClientPipeline()" title="Baixa a esteira deste cliente como imagem, para enviar a ele">⤓ Exportar imagem</button>
          <div class="tfilters" id="raw-filters">
            <button class="tfbtn" id="rfbug" onclick="toggleRawFilter('bug')">🐛 Bug prod.</button>
            <button class="tfbtn" id="rfval" onclick="toggleRawFilter('val')">★ Melhorias</button>
  <button class="tfbtn" id="rfrework" onclick="toggleRawFilter('rework')">↩ Retrabalho</button>
            <button class="tfbtn" id="rfepic" onclick="toggleRawFilter('epic')">◈ Épico</button>
          </div>
          @can('create-tickets')
          <button type="button" class="ticket-btn" onclick="NewTicket.open()">+ Novo Ticket</button>
          @endcan
        </div>
        <div class="tbar raw-viewbar">
          <div class="raw-views" id="raw-views" role="group" aria-label="Visualização">
            <button type="button" data-view="table" aria-pressed="true" onclick="chooseRawView('table')">☰ Tabela</button>
            <button type="button" data-view="board" aria-pressed="false" onclick="chooseRawView('board')">▦ Kanban</button>
            <button type="button" data-view="list" aria-pressed="false" onclick="chooseRawView('list')">≡ Lista agrupada</button>
          </div>
          <label class="raw-group" hidden>Agrupar por
            <select id="rawGroupSel" onchange="chooseRawGroup(this.value)"></select>
          </label>
        </div>
        <div class="tbar" style="border-top:none;padding-top:0;gap:8px;flex-wrap:wrap">
          <select id="rawSpSel" onchange="chooseRawSprint(this.value)" style="font-size:12px;background:var(--bg);border:1px solid var(--border);border-radius:7px;padding:5px 9px;color:var(--text);outline:none;cursor:pointer"><option value="all">Todas as sprints</option></select>
          <details class="msel" id="rawDevMs"></details>
          <details class="msel" id="rawStatusMs"></details>
          <details class="msel" id="rawClientMs"></details>
          <details class="msel" id="rawImpactMs" hidden></details>
          <details class="msel" id="rawOriginMs" hidden></details>
          <details class="msel" id="rawModuleMs" hidden></details>
          <details class="msel" id="rawEffortMs" hidden></details>
          <select id="rawTipoSel" onchange="rawState().tipo=this.value;renderRaw()" style="font-size:12px;background:var(--bg);border:1px solid var(--border);border-radius:7px;padding:5px 9px;color:var(--text);outline:none;cursor:pointer"><option value="all">Todos os tipos</option></select>
          <input class="tsrch" type="text" id="rawSearch" placeholder="Buscar..." oninput="rawState().q=this.value;renderRaw()">
          <button type="button" class="raw-clear" id="rawClear" onclick="clearRawFilters()" hidden>Limpar filtros</button>
        </div>
        <div class="bulk-bar" id="raw-bulk" role="region" aria-label="Alteração em massa" hidden></div>
        <div id="raw-table-view">
        <div class="tscroll">
          <table>
            <thead id="raw-head"></thead>
            <tbody id="raw-body"></tbody>
          </table>
        </div>
        <div class="tfoot">
          <span class="pgr" id="raw-pgr"></span>
        </div>
        </div>
        <div id="raw-board-view" class="raw-board-view" hidden></div>
      </div>
    </div>
    @endif

    @include('forecast')
    @include('consumption')
    @include('release')
    @include('control-tower')
    @include('burndown')
    @include('planning')
    @include('daily')
    @include('review')
@include('okrs')
    @can('access-screen', 'scrum-indicators')
    @include('scrum-indicators')
    @endcan
    @include('retro')
    @include('users')

    <!-- SEM ACESSO -->
    <div class="page" id="page-no-access">
      <p class="empty-state">Você não tem acesso a esta tela. Use o menu lateral para abrir uma tela liberada ou peça acesso a quem administra os usuários.</p>
    </div>
    <!-- CAPACITY -->
    <div class="page" id="page-capacity">
      <header class="cap-hero">
        <div class="cap-heading"><img src="{{ asset('yuv-logo.png') }}" alt="YUV"><span class="cap-divider"></span><div><h1>Capacidade e execução da sprint</h1><p>Planejado, suporte não planejado e entregas por desenvolvedor</p></div></div>
        <div class="cap-filters">
          <label>Sprint <select id="cap-sprint" aria-label="Selecionar sprint"></select></label>
          <span id="cap-dates">Datas não disponíveis</span>
        </div>
      </header>
      <div class="cap-info"><span class="cap-info-icon" aria-hidden="true">i</span><strong id="cap-reference"></strong><span id="cap-calendar"></span><label class="cap-dev-filter">Dev <select id="cap-developer" aria-label="Filtrar desenvolvedor ou time"><option value="all">Todos</option></select></label><span id="cap-last-sync" role="status">Carregando dados...</span></div>
      <section class="team-summary-rows team-summary-compact" id="cap-teams" aria-label="Capacidade da sprint: previsto e registrado"></section>
      <p id="cap-pace" class="cap-pace" role="status"></p>
      <div id="cap-error" class="cap-message cap-error" role="status" hidden></div>
      <details id="cap-quality" class="cap-quality" hidden><summary id="cap-warning-summary"></summary><div id="cap-warning" class="cap-message cap-warning"></div></details>
      <div class="cap-table-scroll"><table class="cap-table"><thead><tr class="cap-groups">
        <th rowspan="2">Desenvolvedor</th><th rowspan="2" id="cap-hours-head" title="Capacidade da pessoa nesta sprint. Sem valor salvo, vale o da última sprint salva; sem nenhum, o padrão das Configurações. Só o Maestro Scrum altera.">Disponíveis ✎</th>
        <th colspan="4" class="cap-group-start cap-group-estimate">Horas previstas <small>tempo estimado</small></th>
        <th colspan="4" class="cap-group-start cap-group-real">Horas registradas <small>tempo real</small></th>
        <th colspan="3" class="cap-group-start cap-group-kpi">Indicadores</th>
      </tr><tr>
        <th class="cap-group-start" title="Soma das estimativas dos itens planejados">Planejadas</th><th title="Soma das estimativas dos itens não planejados: suporte + outros tipos">Não planejadas</th><th class="cap-total" title="Planejadas + Não planejadas">Total</th><th class="cap-balance" title="Disponíveis − Horas previstas totais">Saldo final</th>
        <th class="cap-group-start" title="Tempo real dos itens planejados">Planejadas</th><th title="Tempo real dos itens não planejados: suporte + outros tipos">Não planejadas</th><th class="cap-total" title="Planejadas + Não planejadas">Total</th><th class="cap-balance" title="Disponíveis − Horas registradas totais">Saldo atual</th>
        <th class="cap-group-start" title="Registradas ÷ capacidade transcorrida até hoje">Utilização até hoje</th><th title="Estimativas dos itens planejados concluídos ÷ todas as estimativas planejadas">Entrega do planejado</th><th title="Real suporte ÷ Registradas">Impacto do suporte</th>
      </tr></thead><tbody id="cap-body"><tr><td colspan="13" class="cap-empty">Carregando...</td></tr></tbody></table></div>
      <div class="cap-formulas"><div><span class="cap-formula-icon cap-green" aria-hidden="true">⇥</span><span><strong>Saldo final</strong><small>Disponíveis − previstas totais: o que sobra (ou falta) se tudo o que está previsto for executado</small></span></div><div><span class="cap-formula-icon cap-green" aria-hidden="true">◷</span><span><strong>Saldo atual</strong><small>Disponíveis − registradas totais: horas ainda livres na sprint até agora</small></span></div><div><span class="cap-formula-icon cap-orange" aria-hidden="true">▥</span><span><strong>Utilização até hoje</strong><small>Registradas ÷ capacidade até hoje</small></span></div><div><span class="cap-formula-icon cap-blue" aria-hidden="true">◎</span><span><strong>Entrega do planejado</strong><small>Estimativas concluídas ÷ estimativas planejadas</small></span></div><div><span class="cap-formula-icon cap-purple" aria-hidden="true">◔</span><span><strong>Impacto do suporte</strong><small>Real suporte ÷ Registradas</small></span></div></div>
      <p class="cap-note">Saldo atual inclui o período restante da sprint. Horas sem apontamento não indicam, por si só, ociosidade.</p>
      <p class="cap-note">Entrega do planejado considera as estimativas das tarefas concluídas, e não o tempo real gasto.</p>
      <section id="cap-pending" class="cap-extra" hidden></section>
      <section id="cap-unassigned" class="cap-extra" hidden></section>
      <section id="cap-outside" class="cap-extra" hidden></section>
    </div>

    <!-- PAINEL DO BOMBEIRO -->
    <div class="page" id="page-bombeiro">
      <div class="fire-hero">
        <div class="fire-brand"><img src="{{ asset('yuv-logo.png') }}" alt="YUV"></div>
        <div class="fire-hero-copy"><div class="fire-eyebrow">PAINEL DO BOMBEIRO{{ config('metrics.tasks_source') === 'metrics' ? '' : ' · MONDAY' }}</div><h1>Sustentação</h1><p id="fire-context">Carregando quadro e sprint...</p></div>
        <div class="fire-hero-orb" aria-hidden="true"></div>
      </div>
      <div class="fire-toolbar">
        <label for="fire-sprint">Sprint <select id="fire-sprint" aria-label="Filtrar sprint do Painel do Bombeiro"></select></label>
        <div class="fire-toolbar-actions">
          <span id="fire-last-sync" role="status">Aguardando primeira consulta</span>
          @can('create-tickets')
          <button type="button" class="ticket-btn" onclick="NewTicket.open()">+ Novo Ticket</button>
          @endcan
          <button type="button" id="fire-refresh">Atualizar agora</button>
          <button type="button" id="fire-audio-toggle" aria-pressed="true">Silenciar alertas</button>
          <button type="button" id="fire-audio-test" aria-label="Testar toque completo" title="Testar toque completo (aprox. 8 s)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M11 5 6 9H3v6h3l5 4V5Z"/><path d="M15 9a5 5 0 0 1 0 6"/><path d="M18 6a9 9 0 0 1 0 12"/></svg></button>
        </div>
      </div>
      <div id="fire-audio-state" class="fire-audio-state" role="status">Alertas sonoros ativados · clique ou toque na página para liberar o áudio</div>
      <div id="fire-error" class="fire-error" role="status" hidden></div>
      <div id="fire-alert" class="fire-alert" role="alert" hidden>
        <span class="fire-siren" aria-hidden="true">🚨</span>
        <div><strong id="fire-alert-title">Nova demanda de suporte</strong><div id="fire-alert-items"></div></div>
        <button type="button" id="fire-alert-close" aria-label="Fechar aviso">×</button>
      </div>
      <div class="fire-board" id="fire-board" aria-label="Kanban de demandas de suporte">
        <section class="fire-lane fire-lane-backlog" aria-labelledby="fire-backlog-title"><header><h2 id="fire-backlog-title">Backlog</h2><span id="fire-backlog-count">0</span></header><div class="fire-lane-list" id="fire-backlog"></div></section>
        <section class="fire-lane fire-lane-progress" aria-labelledby="fire-progress-title"><header><h2 id="fire-progress-title">Em andamento</h2><span id="fire-progress-count">0</span></header><div class="fire-lane-list" id="fire-progress"></div></section>
        <section class="fire-lane fire-lane-test" aria-labelledby="fire-test-title"><header><h2 id="fire-test-title">Em teste</h2><span id="fire-test-count">0</span></header><div class="fire-lane-list" id="fire-test"></div></section>
        <section class="fire-lane fire-lane-done" aria-labelledby="fire-done-title"><header><h2 id="fire-done-title">Concluído</h2><span id="fire-done-count">0</span></header><div class="fire-lane-list" id="fire-done"></div></section>
      </div>
    </div>

    <!-- PAINEL DA SPRINT -->
    <div class="page" id="page-sprint-panel">
      <div class="fire-hero">
        <div class="fire-brand"><img src="{{ asset('yuv-logo.png') }}" alt="YUV"></div>
        <div class="fire-hero-copy"><div class="fire-eyebrow">ACOMPANHAMENTO DE DEMANDAS{{ config('metrics.tasks_source') === 'metrics' ? '' : ' · MONDAY' }}</div><h1 id="sp-title">Painel da Sprint</h1><p id="sp-context">Aguardando dados do {{ config('metrics.tasks_source') === 'metrics' ? 'Metrics' : 'Monday' }}...</p></div>
        <div class="fire-hero-orb" aria-hidden="true"></div>
      </div>
      <div class="fire-toolbar">
        <label for="sp-sprint">Sprint <select id="sp-sprint" aria-label="Filtrar sprint do Painel da Sprint"></select></label>
        <div class="fire-toolbar-actions"><span id="sp-last-sync" role="status">Aguardando primeira consulta</span><button type="button" id="sp-refresh">Atualizar agora</button></div>
      </div>
      <div id="sp-error" class="fire-error" role="status" hidden></div>
      <div class="fire-board" id="sp-board" aria-label="Kanban de demandas da sprint que não são de suporte">
        <section class="fire-lane fire-lane-backlog" aria-labelledby="sp-backlog-title"><header><h2 id="sp-backlog-title">Backlog</h2><span id="sp-backlog-count">0</span></header><div class="fire-lane-list" id="sp-backlog"></div></section>
        <section class="fire-lane fire-lane-progress" aria-labelledby="sp-progress-title"><header><h2 id="sp-progress-title">Em andamento</h2><span id="sp-progress-count">0</span></header><div class="fire-lane-list" id="sp-progress"></div></section>
        <section class="fire-lane fire-lane-test" aria-labelledby="sp-test-title"><header><h2 id="sp-test-title">Em teste</h2><span id="sp-test-count">0</span></header><div class="fire-lane-list" id="sp-test"></div></section>
        <section class="fire-lane fire-lane-done" aria-labelledby="sp-done-title"><header><h2 id="sp-done-title">Concluído</h2><span id="sp-done-count">0</span></header><div class="fire-lane-list" id="sp-done"></div></section>
      </div>
      <div class="sprint-panel-note">Backlog inclui “Pronto pra iniciar” e “Pronto para começar” · “Implementado” equivale a concluído</div>
    </div>

    <!-- CONFIGURAÇÕES -->
    <div class="page" id="page-settings" data-tasks-source="{{ config('metrics.tasks_source', 'monday') }}">
      <div class="settings-card">
        <h2>Fonte do trabalho</h2>
        <p id="settings-source-description">{{ config('metrics.tasks_source') === 'metrics' ? 'As tasks, sprints e responsáveis são do Metrics. Não é necessário vincular uma pessoa do Monday para trabalhar.' : 'O Monday é a fonte durante a transição. As opções próprias do Metrics podem ser preparadas abaixo.' }}</p>
        <p class="settings-message" id="settings-people-review" aria-live="polite"></p>
      </div>
      <div class="settings-card" id="final-sync-card">
        <h2>Sincronização final com o Monday</h2>
        <p>Traz do Monday, uma última vez, todos os dados dos quadros Funil, Backlog e Tarefas (sprints, épicos, colunas, cards, arquivados, comentários, anexos e histórico), as opções dos campos e os responsáveis. Só lê o Monday: nada é alterado lá. A execução começa em até um minuto e pode levar alguns minutos.</p>
        <div class="settings-actions">
          <button type="button" id="final-sync-run">Sincronização final com o Monday</button>
          <button type="button" class="secondary" id="final-sync-again" hidden>Rodar de novo</button>
          <button type="button" class="secondary" id="final-sync-options" title="Traz do Monday só as colunas e as opções dos campos de seleção (status, tipo, prioridade e colunas personalizadas), sem importar cards. Leva alguns segundos.">Recarregar opções das colunas</button>
        </div>
        <p class="settings-message" id="final-sync-status" aria-live="polite"></p>
        <details id="final-sync-details" hidden><summary>Resultado da última execução</summary><pre id="final-sync-output" style="max-height:260px;overflow:auto;white-space:pre-wrap;font-size:12px"></pre></details>
      </div>
      <div id="legacy-monday-settings" @if (config('metrics.tasks_source') === 'metrics' && ! config('metrics.mirror_to_monday')) hidden @endif>
      <div class="sec"><span class="sec-label">integração com Monday</span><div class="sec-line"></div></div>
      <div class="settings-card">
        <h2>Conexão</h2>
        <p>Informe o ID do quadro e um token pessoal da API do Monday com acesso de leitura. O token é criptografado no banco de dados do servidor.</p>
        <div class="settings-grid">
          <label class="settings-field">ID do quadro<input id="monday-board" inputmode="numeric" autocomplete="off" placeholder="Ex.: 1234567890"></label>
          <label class="settings-field">Token da API<input id="monday-token" type="password" autocomplete="off" placeholder="Informe para cadastrar ou substituir"></label>
          <label class="settings-field">Atualização automática
            <select id="monday-refresh">
              <option value="0">Desligada (somente manual)</option>
              <option value="5" selected>A cada 5 minutos</option>
              <option value="10">A cada 10 minutos</option>
              <option value="15">A cada 15 minutos</option>
              <option value="30">A cada 30 minutos</option>
              <option value="60">A cada 60 minutos</option>
            </select>
          </label>
        </div>
        <label class="settings-field" id="monday-board-picker-wrap" style="display:none">Quadros disponíveis<select id="monday-board-picker" onchange="chooseMondayBoard()"></select></label>
        <div class="settings-actions">
          <button type="button" class="secondary" id="monday-boards" onclick="findMondayBoards()">Localizar quadros</button>
          <button type="button" class="secondary" id="monday-inspect" onclick="inspectMonday()">Buscar colunas</button>
          <button type="button" class="secondary" id="monday-save-refresh" onclick="saveMondayRefresh()">Salvar intervalo</button>
        </div>
        <div class="settings-message" id="monday-connection">Configure a integração com o Monday para carregar dados atuais.</div>
        <div class="settings-message" id="monday-refresh-status" aria-live="polite"></div>
      </div>
      <div class="settings-card">
        <h2>Abas Roadmap e Backlog</h2>
        <p>Quadros do Monday exibidos nas abas Roadmap e Backlog da tela Tarefas (por exemplo, o Funil de Demandas e o Product Backlog). As colunas Status, Impacto ou Severidade, Tipo, Origem, Módulo, Esforço, Pessoas, Cliente e Solicitante são reconhecidas pelo título. Deixe vazio para desligar a aba.</p>
        <div class="settings-grid">
          <label class="settings-field">ID do quadro do Roadmap<input id="roadmap-board" inputmode="numeric" autocomplete="off" placeholder="Ex.: 18401224089"></label>
          <label class="settings-field">ID do quadro do Backlog<input id="backlog-board" inputmode="numeric" autocomplete="off" placeholder="Ex.: 18432927592"></label>
        </div>
        <div class="settings-actions">
          <button type="button" id="board-tabs-save" onclick="saveBoardTabs()">Salvar quadros das abas</button>
        </div>
        <div class="settings-message" id="board-tabs-status" aria-live="polite"></div>
      </div>
      <div class="settings-card" id="monday-mapping-card" style="display:none">
        <h2>Colunas do quadro</h2>
        <p>Confira a correspondência com os indicadores. A coluna Sprint é obrigatória. Subtarefas ficam fora da contagem de tarefas para evitar duplicações.</p>
        <div class="settings-grid" id="monday-mapping"></div>
        <div class="settings-actions">
          <button type="button" id="monday-save" onclick="saveMonday()">Salvar configuração</button>
          <button type="button" class="secondary" id="monday-sync" onclick="syncMonday()">Atualizar dados agora</button>
        </div>
        <div class="settings-message" id="monday-sync-status"></div>
      </div>
      </div>
      <div class="settings-card">
        <h2>Regras dos indicadores</h2>
        <p>Valem para todas as telas. Concluído é somente "Implementado"; "Aguardando Deploy" e "QA - Aprovado" contam como feitos, não entregues; cancelados, descontinuados e despriorizados saem do total da sprint.</p>
        <div class="settings-grid">
          <label class="settings-field">Capacidade padrão por pessoa (horas por sprint)<input id="metric-capacity" type="number" min="0" max="200" step="0.5"></label>
        </div>
        <div class="team-settings" id="team-settings">
          <h3>Times da capacidade</h3>
          <p><strong>Full stack</strong> atende os itens da sprint e a sustentação (a reserva do Bombeiro sai da capacidade dele). <strong>Projetos (IA)</strong> atende demandas próprias: aparece no total e nas telas, mas fica fora da conta da sprint. Quem fica <strong>sem time</strong> não entra em nenhuma métrica por pessoa (ex.: QA, gestores); os cards dele continuam nos totais da sprint. As horas de cada pessoa são ajustadas no Capacity.</p>
          <div class="team-toolbar">
            <input type="search" id="team-search" placeholder="Buscar pessoa" aria-label="Buscar pessoa">
            <label class="team-only"><input type="checkbox" id="team-only-classified"> Só quem tem time</label>
            <span class="team-counts" id="team-counts" aria-live="polite"></span>
          </div>
          <div class="team-legacy" id="team-legacy" hidden></div>
          <div class="team-list" id="team-list" role="list" aria-label="Pessoas e seus times"></div>
        </div>
        <div class="settings-actions"><button type="button" id="metric-save" onclick="saveMetricSettings()">Salvar regras e times</button></div>
        <div class="settings-message" id="metric-status" aria-live="polite"></div>
      </div>
      <div class="settings-card" id="task-option-settings">
        <h2>Opções dos campos das tasks</h2>
        <p>Cadastre status, tipos, prioridades e planejamento por quadro. Opções gerais valem quando o quadro não tem opções próprias. Arquivar ou renomear uma opção preserva o texto das tasks e do histórico existentes.</p>
        <form id="task-option-form">
          <div class="settings-grid">
            <label class="settings-field">Quadro<select id="task-option-board"><option value="">Geral</option><option value="funil">Funil de Demandas</option><option value="backlog">Backlog</option><option value="tarefas">Tarefas</option></select></label>
            <label class="settings-field">Campo<select id="task-option-field"><option value="status">Status</option><option value="type">Tipo</option><option value="priority">Prioridade</option><option value="planned">Planejamento</option></select></label>
            <label class="settings-field">Rótulo<input id="task-option-label" required maxlength="80"></label>
            <label class="settings-field">Cor<input id="task-option-color" type="color" value="#579bfc"></label>
            <label class="settings-field">Ordem<input id="task-option-position" type="number" value="0" min="0" max="65535" required></label>
          </div>
          <div class="settings-actions"><button type="submit" id="task-option-save">Adicionar opção</button><button type="button" class="secondary" id="task-option-cancel" hidden>Cancelar edição</button></div>
        </form>
        <div class="settings-message" id="task-option-status" aria-live="polite"></div>
        <div style="overflow:auto"><table class="dt" aria-label="Opções configuradas"><thead><tr><th>Quadro</th><th>Campo</th><th>Rótulo</th><th>Situação</th><th>Ações</th></tr></thead><tbody id="task-option-rows"></tbody></table></div>
      </div>
      <div class="settings-card" id="board-columns-card">
        <style>
          #board-columns-card .bc-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:8px 0 12px}
          #board-columns-card .bc-tab{border:1px solid currentColor;background:transparent;color:inherit;opacity:.65;border-radius:999px;padding:4px 12px;cursor:pointer}
          #board-columns-card .bc-tab.active{opacity:1;font-weight:700}
          #board-columns-card .bc-option{display:inline-flex;align-items:center;gap:4px;margin:0 6px 2px 0;white-space:nowrap}
          #board-columns-card .bc-dot{width:10px;height:10px;border-radius:50%;display:inline-block}
          #board-columns-card .bc-badge{font-size:11px;border:1px solid currentColor;border-radius:4px;padding:0 4px;opacity:.7}
          #board-columns-card .bc-move{background:transparent;border:0;color:inherit;cursor:pointer;padding:0 2px}
          #board-columns-card .bc-move:disabled{opacity:.25;cursor:default}
          #board-columns-card tr.bc-archived{opacity:.55}
          #board-columns-card textarea{width:100%;min-height:90px;font:inherit}
        </style>
        <h2>Colunas dos quadros</h2>
        <p>As colunas de cada quadro, na ordem das telas. As fixas são os campos da task: só o nome, a ordem e ocultar mudam. As personalizadas (inclusive as trazidas do Monday) podem ter qualquer tipo; arquivar guarda os valores das tasks.</p>
        <div class="bc-tabs" id="board-columns-tabs" role="tablist" aria-label="Quadro"></div>
        <form id="board-columns-form" hidden>
          <div class="settings-grid">
            <label class="settings-field">Nome da coluna<input id="board-column-label" required maxlength="120"></label>
            <label class="settings-field">Tipo<select id="board-column-type"></select></label>
          </div>
          <label class="settings-field" id="board-column-options-wrap" hidden>Opções (uma por linha; cor opcional no fim, ex.: <code>Cliente #00c875</code>)<textarea id="board-column-options"></textarea></label>
          <div class="settings-actions"><button type="submit" id="board-column-save">Adicionar coluna</button><button type="button" class="secondary" id="board-column-cancel" hidden>Cancelar edição</button></div>
        </form>
        <p id="board-columns-readonly" hidden>Você vê as colunas, mas só quem pode editar as tasks deste quadro altera.</p>
        <label class="settings-field" style="flex-direction:row;align-items:center;gap:6px"><input type="checkbox" id="board-columns-archived"> Mostrar arquivadas</label>
        <div class="settings-message" id="board-columns-status" aria-live="polite"></div>
        <div style="overflow:auto"><table class="dt" aria-label="Colunas do quadro"><thead><tr><th>Ordem</th><th>Coluna</th><th>Tipo</th><th>Opções</th><th>Situação</th><th>Ações</th></tr></thead><tbody id="board-columns-rows"></tbody></table></div>
      </div>
      <div class="settings-card" id="board-mapping-settings">
        <h2>Mapeamento entre quadros</h2>
        <p>Ao mover tasks de um quadro para outro, cada valor de status, tipo, prioridade e planejamento vai para a opção correspondente no destino. Sem mapeamento salvo, vale o mesmo rótulo ou um equivalente (sem diferenciar acento e maiúsculas); aqui você define o que fazer com os demais. O diálogo de mover sempre mostra a prévia antes de gravar.</p>
        <form id="board-mapping-form">
          <div class="settings-grid">
            <label class="settings-field">De<select id="board-mapping-from"><option value="tarefas">Tarefas</option><option value="backlog">Backlog</option><option value="funil">Funil de Demandas</option></select></label>
            <label class="settings-field">Para<select id="board-mapping-to"><option value="funil">Funil de Demandas</option><option value="backlog" selected>Backlog</option><option value="tarefas">Tarefas</option></select></label>
            <label class="settings-field">Campo<select id="board-mapping-field"><option value="status">Status</option><option value="type">Tipo</option><option value="priority">Prioridade</option><option value="planned">Planejamento</option></select></label>
            <label class="settings-field">Valor na origem<input id="board-mapping-from-value" list="board-mapping-from-options" required maxlength="80"><datalist id="board-mapping-from-options"></datalist></label>
            <label class="settings-field">Valor no destino<select id="board-mapping-to-value"><option value="">Deixar vazio</option></select></label>
          </div>
          <div class="settings-actions"><button type="submit" id="board-mapping-save">Salvar mapeamento</button><button type="button" class="secondary" id="board-mapping-cancel" hidden>Cancelar edição</button></div>
        </form>
        <div class="settings-message" id="board-mapping-status" aria-live="polite"></div>
        <div style="overflow:auto"><table class="dt" aria-label="Mapeamentos salvos"><thead><tr><th>Quadros</th><th>Campo</th><th>Na origem</th><th>No destino</th><th>Ações</th></tr></thead><tbody id="board-mapping-rows"></tbody></table></div>
      </div>
      <div class="settings-card">
        <h2>Como os dados aparecem</h2>
        <p>{{ config('metrics.tasks_source') === 'metrics' ? 'As sprints e o histórico ficam no banco do Metrics. Os indicadores usam os responsáveis cadastrados aqui e preservam os dados das sprints encerradas.' : 'As sprints vêm do Monday e seu histórico é copiado para o banco local durante a transição.' }}</p>
      </div>
    </div>

  </div>
</div>
<div id="tower-toast" role="status" aria-live="polite" hidden></div>
<div id="carousel-controls" role="toolbar" aria-label="Controles da apresentação" hidden>
  <span id="carousel-current">Sustentação · 1/2</span>
  <button type="button" id="carousel-prev" aria-label="Painel anterior" title="Painel anterior">‹</button>
  <button type="button" id="carousel-pause" aria-pressed="false">⏸ Pausar</button>
  <button type="button" id="carousel-next" aria-label="Próximo painel" title="Próximo painel">›</button>
  <label for="carousel-interval">Trocar a cada <select id="carousel-interval" aria-label="Intervalo de troca"><option value="15">15 s</option><option value="30" selected>30 s</option><option value="45">45 s</option><option value="60">60 s</option><option value="90">90 s</option></select></label>
  <button type="button" id="carousel-fullscreen" title="Abrir tela cheia">⛶ Tela cheia</button>
  {{-- Na apresentação a barra superior some: o tour da tela fica aqui. --}}
  <button type="button" id="carousel-tour" onclick="Tour.startScreen('carousel')" title="Tour guiado da apresentação">? Tour</button>
  <button type="button" id="carousel-exit">Sair</button>
  <span id="carousel-status" role="status">Troca automática a cada 30 segundos</span>
</div>
<script src="{{ URL::versioned('sprint-rules.js') }}"></script>
<script src="{{ URL::versioned('kpi-table.js') }}"></script>
<script src="{{ URL::versioned('responsive.js') }}"></script>
<script>
const DATA=[];
/** Com as tasks no Metrics, a tela Tarefas é o quadro completo (public/kanban.js) e a lista lida do Monday fica de fora. */
const RAW_IS_BOARD=@json(config('metrics.tasks_source') === 'metrics');

// ── CONFIG ────────────────────────────────────────────────────────────────────
const SPRINTS=[];
const EPICOS_LIST=[];
const DEVS=[];
const PAL=['#1d6ef5','#7c3aed','#0d9488','#d97706','#dc2626','#059669','#9333ea','#0891b2','#be185d','#65a30d','#475569'];
const FONT={family:"'DM Sans',sans-serif",size:11};
const GRID='rgba(0,0,0,.05)';
const TK={color:'#94a3b8',font:FONT};

// ── UTILS ─────────────────────────────────────────────────────────────────────
const pct=(a,b)=>b===0?0:Math.round(a/b*100);
const f1=v=>parseFloat(v.toFixed(1));
const clean=v=>v==null?'':String(v).trim();
const esc=v=>clean(v).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function filtSp(sp){return DATA.filter(x=>x.Sprint===sp);}
function devPeople(r){return clean(r.Responsavel).split(',').map(x=>x.trim()).filter(Boolean);}
/** Arrastado: marca do servidor — a parte inacabada ficou como cópia "(copy)" na sprint anterior. Card só movido de uma sprint para a outra não conta. */
function isArrastado(item){return !!item.Arrastado;}
function sprintRangeLabel(){return SPRINTS.length?`S${SPRINTS[0]}–S${SPRINTS.at(-1)}`:'';}
function toNum(v){if(!v) return 0; try{return parseFloat(String(v).replace(',','.'))||0;}catch{return 0;}}

// ── METRICS ───────────────────────────────────────────────────────────────────
function spMetrics(sp){return metricsOf(filtSp(sp));}
/**
 * Indicadores de um conjunto de cards: os de uma sprint (tela Sprints) ou os de todas (Dashboard).
 * Itens cancelados, descontinuados ou despriorizados saem do total e são contados como retirados do escopo.
 */
function metricsOf(all){
  const d=all.filter(x=>!SprintRules.isRemoved(x.Status));
  const removed=all.length-d.length;
  const tot=d.length;
  const done=d.filter(x=>SprintRules.isDone(x.Status)).length;
  const waiting=d.filter(x=>SprintRules.isDoneNotDelivered(x.Status)).length;
  const open=d.filter(x=>SprintRules.isOpen(x.Status)).length;
  // Desenvolvimento concluído: já saiu do dev (Implementado, Aguardando Deploy, QA em teste ou aprovado); QA - Reprovado volta ao dev.
  const devFinishedItems=d.filter(x=>SprintRules.isDone(x.Status)||SprintRules.isDoneNotDelivered(x.Status)||(SprintRules.isInTest(x.Status)&&SprintRules.normalize(x.Status)!=='qa - reprovado'));
  const devFinished=devFinishedItems.length;
  // Em teste: mesma coluna "Em teste" dos painéis (QA - Testes, QA - Reprovado e QA - Aprovado).
  const inTestItems=d.filter(x=>SprintRules.isInTest(x.Status));
  const inTest=inTestItems.length;
  const inTestRejected=inTestItems.filter(x=>SprintRules.normalize(x.Status)==='qa - reprovado').length;
  const inTestApproved=inTestItems.filter(x=>SprintRules.normalize(x.Status)==='qa - aprovado').length;
  const unplan=d.filter(x=>x.Planejada==='Não Planejado').length;
  const rework=d.filter(x=>x.Retrabalho).length;
  const bugs=d.filter(x=>x.BugProducao).length;
  const valor=d.filter(x=>x.ValorAgregado).length;
  const drag=d.filter(x=>isArrastado(x)).length;
  const withEst=d.filter(x=>x.EstH>0).length;
  const epicItems=d.filter(x=>x.Epico).length;
  const unplanCrit=d.filter(x=>x.Planejada==='Não Planejado'&&x.Prioridade==='Crítica').length;
  const unplanBug=d.filter(x=>x.Planejada==='Não Planejado'&&x.Tipo==='Bug').length;
  const supportItems=d.filter(x=>SprintRules.normalize(x.Tipo)==='suporte');
  const support=supportItems.length;
  const supportDone=supportItems.filter(x=>SprintRules.isDone(x.Status)).length;
  // Planejados e não planejados da sprint excluem o suporte, como as origens da torre de controle.
  const sprintItems=d.filter(x=>SprintRules.normalize(x.Tipo)!=='suporte');
  const plannedItems=sprintItems.filter(x=>SprintRules.normalize(x.Planejada)==='planejada');
  const unplannedItems=sprintItems.filter(x=>SprintRules.normalize(x.Planejada)!=='planejada');
  const planned=plannedItems.length,plannedDone=plannedItems.filter(x=>SprintRules.isDone(x.Status)).length;
  const unplanned=unplannedItems.length,unplannedDone=unplannedItems.filter(x=>SprintRules.isDone(x.Status)).length;
  const unplannedCrit=unplannedItems.filter(x=>x.Prioridade==='Crítica').length;
  const unplannedBug=unplannedItems.filter(x=>x.Tipo==='Bug').length;
  // Escopo limpo = escopo estável: quanto dos cards fora do suporte foi planejado, independente do status.
  const cleanItems=plannedItems;
  const cleanScope=cleanItems.length;
  // Tasks por indicador, listadas no modal ao clicar no card.
  const lists={
    tot:d,done:d.filter(x=>SprintRules.isDone(x.Status)),devFinished:devFinishedItems,waiting:d.filter(x=>SprintRules.isDoneNotDelivered(x.Status)),inTest:inTestItems,
    open:d.filter(x=>SprintRules.isOpen(x.Status)),planned:plannedItems,unplanned:unplannedItems,support:supportItems,
    rework:d.filter(x=>x.Retrabalho),clean:cleanItems,
    drag:d.filter(x=>isArrastado(x)),noEst:d.filter(x=>!(x.EstH>0)),bugs:d.filter(x=>x.BugProducao),
    valor:d.filter(x=>x.ValorAgregado),epic:d.filter(x=>x.Epico),
  };
  const epicDone=d.filter(x=>x.Tipo==='Épico'&&SprintRules.isDone(x.Status)).length;
  return {lists,tot,done,waiting,inTest,inTestRejected,inTestApproved,open,removed,unplan,rework,bugs,valor,drag,withEst,epicItems,epicDone,cleanScope,unplanCrit,unplanBug,support,supportDone,
    planned,plannedDone,unplanned,unplannedDone,unplannedCrit,unplannedBug,unplannedPct:pct(unplanned,tot),
    conclusao:pct(done,tot),devFinished,devFinishedPct:pct(devFinished,tot),reworkPct:pct(rework,tot),aderencia:pct(withEst,tot),
    arrastPct:pct(drag,tot),cleanPct:pct(cleanScope,sprintItems.length),epicPct:pct(epicItems,tot),
    interruptPct:pct(unplan,tot)};
}
function precStats(rows){
  const both=rows.filter(x=>x.EstH>0&&x.RealH>0);
  if(!both.length) return {avg:null,label:'sem dados'};
  const avg=both.reduce((s,x)=>s+((x.RealH-x.EstH)/x.EstH*100),0)/both.length;
  return {avg,label:Math.abs(avg)<5?'preciso':avg>0?`subestimou ${f1(avg)}%`:`superestimou ${f1(Math.abs(avg))}%`};
}

// ── CHARTS ────────────────────────────────────────────────────────────────────
const charts={};
function mk(id,cfg){
  const el=document.getElementById(id);
  if(!el) return;
  if(charts[id]) charts[id].destroy();
  charts[id]=new Chart(el.getContext('2d'),cfg);
}
function bOpts(unit='',yMin=undefined){
  const o={responsive:true,maintainAspectRatio:false,
    plugins:{legend:{labels:{color:'#64748b',font:FONT,boxWidth:12}},tooltip:{callbacks:{label:c=>`${c.dataset.label||''}: ${c.parsed.y}${unit}`}}},
    scales:{x:{ticks:TK,grid:{color:GRID}},y:{ticks:{...TK,...(unit?{callback:v=>v+unit}:{})},grid:{color:GRID}}}};
  if(yMin!==undefined) o.scales.y.min=yMin;
  return o;
}
/**
 * Mostra os números sem depender do hover: % em cada fatia e total no centro das roscas, valor na ponta das barras.
 * Só atua nos gráficos que ligam plugins.valueLabels.display.
 */
Chart.register({id:'valueLabels',defaults:{display:false},afterDatasetsDraw(chart,args,opts){
  if(!opts.display) return;
  const {ctx}=chart;
  ctx.save();ctx.font="600 10.5px 'DM Sans',sans-serif";ctx.textBaseline='middle';
  chart.data.datasets.forEach((ds,i)=>{
    const meta=chart.getDatasetMeta(i);
    if(meta.hidden) return;
    if(meta.type==='doughnut'){
      const total=ds.data.reduce((s,v,j)=>s+(chart.getDataVisibility(j)?Number(v)||0:0),0);
      ctx.textAlign='center';ctx.fillStyle='#fff';
      meta.data.forEach((arc,j)=>{
        const v=Number(ds.data[j])||0;
        if(!total||!v||!chart.getDataVisibility(j)||v/total<.05) return;
        const {x,y}=arc.tooltipPosition();
        ctx.fillText(`${Math.round(v/total*100)}%`,x,y);
      });
      const {x,y}=meta.data[0]||{};
      if(x===undefined) return;
      ctx.fillStyle=Theme.color('#0d1117');ctx.font="700 18px 'DM Sans',sans-serif";ctx.fillText(String(total),x,y-7);
      ctx.fillStyle=Theme.color('#64748b');ctx.font="500 10px 'DM Sans',sans-serif";ctx.fillText(opts.unit||'itens',x,y+9);
      return;
    }
    const horizontal=chart.options.indexAxis==='y';
    ctx.textAlign=horizontal?'left':'center';ctx.fillStyle=Theme.color('#334155');
    meta.data.forEach((bar,j)=>{
      const v=Number(ds.data[j])||0;
      if(v) ctx.fillText(String(v),horizontal?bar.x+4:bar.x,horizontal?bar.y:bar.y-7);
    });
  });
  ctx.restore();
}});
/** Legenda da rosca com quantidade e % de cada fatia. */
function donutLegendLabels(chart){
  const data=chart.data.datasets[0]?.data||[];
  const total=data.reduce((s,v,j)=>s+(chart.getDataVisibility(j)?Number(v)||0:0),0);
  return Chart.overrides.doughnut.plugins.legend.labels.generateLabels(chart)
    .map(l=>({...l,text:`${l.text}: ${data[l.index]}${!l.hidden&&total?` (${Math.round(data[l.index]/total*100)}%)`:''}`}));
}
/** No celular a legenda vai para baixo da rosca, para os textos não serem cortados. */
function donutOpts(){return{responsive:true,maintainAspectRatio:false,plugins:{valueLabels:{display:true},legend:{position:window.matchMedia('(max-width:640px)').matches?'bottom':'right',labels:{color:'#64748b',font:FONT,boxWidth:12,generateLabels:donutLegendLabels}}}};}
function hbarOpts(unit=''){return{...bOpts(unit),indexAxis:'y',plugins:{legend:{labels:{color:'#64748b',font:FONT,boxWidth:12}}}};}

// ── BADGES ────────────────────────────────────────────────────────────────────
function stBadge(s){
  const m={'Implementado':'bd','Aguardando Deploy':'bw','QA - Testes':'bq','QA - Reprovado':'bs','QA - Aprovado':'bval','Em progresso':'bn','Pronto para começar':'bo','Parado':'bs','Próx. Sprint':'bo','Limitação Externa':'bs','Descontinuado':'bs','Despriorizado':'bo'};
  return `<span class="b ${m[s]||'bo'}">${esc(s)}</span>`;
}
function prioBadge(p){const m={'Crítica':'bs','Crítico':'bs','Alta':'bn','Média':'bw','Baixa':'bo'};return `<span class="b ${m[p]||'bo'}">${esc(p)}</span>`;}
function epicBadge(e){return e?`<span class="b bep">${esc(e)}</span>`:'-';}
function boolBadge(v,yes='✓'){return v?`<span class="b bval">${yes}</span>`:`<span style="color:var(--muted);font-size:11px">—</span>`;}
function bugBadge(v){return v?`<span class="b bbug">🐛 bug</span>`:`<span style="color:var(--muted);font-size:11px">—</span>`;}

// ── TREND ─────────────────────────────────────────────────────────────────────
function trendHtml(cur,ref,higherIsBetter=true){
  if(ref===null||ref===undefined) return '';
  const diff=cur-ref;
  if(Math.abs(diff)<0.5) return `<span class="kpi-trend trend-neutral">→ estável</span>`;
  const good=(diff>0)===higherIsBetter;
  const arrow=diff>0?'↑':'↓';
  const cls=good?'trend-good':'trend-bad';
  const unit=typeof cur==='number'&&String(cur).includes('%')||typeof ref==='number'&&ref<=100&&cur<=100?'%':'';
  return `<span class="kpi-trend ${cls}">${arrow} ${f1(Math.abs(diff))}${unit}</span>`;
}

// ── NAVIGATION ────────────────────────────────────────────────────────────────
let currentPage='dashboard', currentSprint=null, timeInited=false;
/** Telas liberadas para o usuário logado; o servidor também bloqueia as APIs de cada tela. */
const ALLOWED_SCREENS=@json(auth()->user()->screenValues());
// Maestro Scrum: ajusta as horas do Capacity e a reserva de suporte (a API confere de novo).
window.CAN_MANAGE_CAPACITY=@json(auth()->user()->can('manage-capacity'));
function canAccessScreen(page){return ALLOWED_SCREENS.includes(page);}
/** Endereço de cada tela (definido em App\Screen): recarregar, voltar e compartilhar o link mantêm a tela aberta. */
const SCREEN_SLUGS=@json(\App\Screen::slugs());
/** URL da tela: a sprint vai no caminho da tela Sprints (/sprints/18) e em ?sprint= nas telas com filtro próprio. */
function screenUrl(page,sp=null){
  const slug=SCREEN_SLUGS[page];
  if(!slug) return location.pathname+location.search;
  // A task aberta no modal (?task=ID / ?item=ID) continua no endereço para o link poder ser encaminhado.
  const current=new URLSearchParams(location.search), keep=new URLSearchParams();
  if(page==='sprint'){ ['task','item'].forEach(k=>{ if(current.has(k)) keep.set(k,current.get(k)); }); return (sp?`/${slug}/${sp}`:`/${slug}`)+(keep.toString()?`?${keep}`:''); }
  if(sp) keep.set('sprint',sp);
  ['task','item'].forEach(k=>{ if(current.has(k)) keep.set(k,current.get(k)); });
  return `/${slug}${keep.toString()?`?${keep}`:''}`;
}
/** Tela e sprint pedidas na URL atual; aceita os links antigos com #tela. */
function screenFromUrl(){
  const [slug,pathSprint]=location.pathname.split('/').filter(Boolean);
  const hash=location.hash.slice(1);
  const page=Object.keys(SCREEN_SLUGS).find(key=>SCREEN_SLUGS[key]===slug)||(SCREEN_SLUGS[hash]?hash:null);
  const sprint=Number(pathSprint||new URLSearchParams(location.search).get('sprint'))||null;
  return {page,sprint};
}
/** Guarda no endereço a sprint escolhida no filtro da própria tela, sem criar nova entrada no histórico. */
function rememberScreenSprint(page,sp){
  if(currentPage!==page||!Number.isInteger(sp)) return;
  const url=screenUrl(page,sp);
  if(url!==location.pathname+location.search) history.replaceState({page,sp},'',url);
}
/**
 * Abre a tela. history: 'push' cria entrada no histórico (clique no menu), 'replace' troca a atual
 * (abertura e recarga dos dados) e 'none' só exibe (botão voltar/avançar do navegador).
 */
function navigate(page,sp=null,{history:mode='push'}={}){
  if(page!=='no-access'&&!canAccessScreen(page)){page=ALLOWED_SCREENS.find(p=>p!=='sprint')||'no-access';sp=null;}
  const previousPage=currentPage, previousSprint=currentSprint;
  if(previousPage==='bombeiro'&&page!=='bombeiro') window.Bombeiro?.leave();
  if(previousPage==='sprint-panel'&&page!=='sprint-panel') window.SprintPanel?.leave();
  if(previousPage==='carousel'&&page!=='carousel') window.PanelCarousel?.leave();
  if(previousPage==='capacity'&&page!=='capacity') window.Capacity?.leave();
  if(previousPage==='forecast'&&page!=='forecast') window.Forecast?.leave();
  if(previousPage==='consumption'&&page!=='consumption') window.Consumption?.leave();
  if(previousPage==='release'&&page!=='release') window.SprintRelease?.leave();
  if(previousPage==='control-tower'&&page!=='control-tower') window.ControlTower?.leave();
  if(previousPage==='burndown'&&page!=='burndown') window.Burndown?.leave();
  if(previousPage==='planning'&&page!=='planning') window.Planning?.leave();
  if(previousPage==='daily-scrum'&&page!=='daily-scrum') window.Daily?.leave();
  if(previousPage==='sprint-retrospective'&&page!=='sprint-retrospective') window.Retro?.leave();
  if(previousPage==='sprint-review'&&page!=='sprint-review') window.Review?.leave();
  if(previousPage==='okrs'&&page!=='okrs') window.Okrs?.leave();
  if(previousPage==='scrum-indicators'&&page!=='scrum-indicators') window.ScrumIndicators?.leave();
  if(previousPage==='users'&&page!=='users') window.Users?.leave();
  if(RAW_IS_BOARD&&previousPage==='raw'&&page!=='raw') window.Kanban?.leave();
  // Tela Sprints: sem número abre a lista (SprintList); com número, os indicadores daquela sprint (vazios se ela não tiver tasks).
  // Nas telas com filtro próprio, a sprint vem da URL ou de quem estava na tela Sprints.
  const hint=page==='sprint'?sp:(sp??(previousPage==='sprint'?previousSprint:null));
  document.querySelectorAll('.page').forEach(e=>e.classList.remove('active'));
  currentPage=page; currentSprint=sp;
  if(mode!=='none'&&page!=='no-access'){
    const url=screenUrl(page,hint);
    if(mode==='push'&&url!==location.pathname+location.search) history.pushState({page,sp:hint},'',url);
    else history.replaceState({page,sp:hint},'',url);
  }
  setActiveNav(`nav-${page}`);
  if(page==='sprint'&&sp!==null){
    const select=document.getElementById('sprintSel');
    if(![...select.options].some(option=>option.value===String(sp))) select.add(new Option(`Sprint ${sp}`,String(sp)));
    select.value=String(sp);
  }
  document.getElementById('page-'+page)?.classList.add('active');
  const titles={dashboard:['Dashboard',SPRINTS.length?`visão geral histórica · sprints ${SPRINTS[0]}–${SPRINTS.at(-1)}`:'aguardando dados do Monday'],sprint:sp===null?['Sprints','todas as sprints · situação, andamento e indicadores']:[`Sprint ${sp}`,`análise detalhada · comparação com sprint ${SPRINTS[SPRINTS.indexOf(sp)-1]||'—'}`],epicos:['Épicos','investimento e histórico por épico'],time:['Time','análise por desenvolvedor'],raw:RAW_IS_BOARD?['Tarefas','Funil, Backlog e Tarefas · tabela, Kanban e visualizações']:['Tarefas','tarefas das sprints · detalhe, status e evidências'],bombeiro:['Painel do Bombeiro','sustentação · atualização a cada 60 segundos'],'sprint-panel':['Painel da Sprint','demandas da sprint · atualização a cada 60 segundos'],carousel:['Apresentação dos Painéis','alternância automática · Sustentação e Sprint'],capacity:['Capacity','capacidade e execução por sprint'],forecast:['Previsibilidade da sprint','demanda restante versus capacidade futura'],consumption:['Consumo de horas | Sprint e Suporte','Onde o esforço do time está sendo consumido'],release:['Release da sprint','Itens implementados, organizados automaticamente por Tipo'],settings:['Configurações','integração com Monday'],users:['Usuários','cadastro e permissões de acesso às telas'],'no-access':['Sem acesso','esta tela não está liberada para o seu usuário'],'control-tower':['Torre de controle','para onde a sprint está indo e quanto tempo resta para manobrar'],burndown:['Burndown','quanto falta implementar na sprint, dia a dia'],planning:['Sprint Planning','planning poker · estimativa em horas dos cards do Backlog do quadro Tarefas'],'daily-scrum':['Daily Scrum','Gerenciamento Ágil · alinhamento diário pessoa por pessoa'],'sprint-review':['Sprint Review','Gerenciamento Ágil · o que foi entregue e o que os interessados acharam'],'sprint-retrospective':['Sprint Retrospective','Gerenciamento Ágil · aprender com a sprint e acompanhar as ações'],okrs:['OKRs do time','Gerenciamento Ágil · se estamos atingindo os resultados-chave'],'scrum-indicators':['Indicadores Scrum','Gerenciamento Ágil · antes e depois das mudanças, no período escolhido']};
  const [t,s]=titles[page]||[page,''];
  document.getElementById('tb-title').textContent=t;
  document.getElementById('tb-sub').textContent=s;
  // Com o resumo de horas na barra, o subtítulo pode ser cortado com reticências: o texto inteiro fica na dica.
  document.getElementById('tb-sub').title=s;
  document.getElementById('tb-right').textContent=sp?`S${sp}`:sprintRangeLabel();
  window.HoursStrip?.render();
  // Botão do tour da tela, no canto direito da barra superior: aparece quando a tela aberta tem tour.
  const tourButton=document.getElementById('tb-tour');
  if(tourButton){const has=Boolean(window.ScreenTours?.has(page));tourButton.hidden=!has;tourButton.title=has?`Tour guiado da tela ${t}`:'';tourButton.setAttribute('aria-label',tourButton.title||'Tour guiado desta tela');}
  dismissSidebar();
  if(page==='dashboard') renderDashboard();
  else if(page==='sprint'){window.SprintList?.toggle(sp===null);if(sp!==null) renderSprint(sp);}
  else if(page==='epicos') renderEpicos();
  else if(page==='time'){if(!timeInited)initTime();renderTime();}
  else if(page==='raw'&&RAW_IS_BOARD) window.Kanban?.enter();
  else if(page==='raw'){if(hint) rawState(isBoardTab()||isOverviewTab()?'tarefas':rawTab).sprint=String(hint);renderRaw();}
  else if(page==='bombeiro') window.Bombeiro?.enter(hint);
  else if(page==='sprint-panel') window.SprintPanel?.enter(hint);
  else if(page==='carousel') window.PanelCarousel?.enter(previousPage==='sprint-panel'?1:0,hint);
  else if(page==='capacity') window.Capacity?.enter(hint);
  else if(page==='forecast') window.Forecast?.enter(hint);
  else if(page==='consumption') window.Consumption?.enter(hint);
  else if(page==='release') window.SprintRelease?.enter(hint);
  else if(page==='control-tower') window.ControlTower?.enter(hint);
  else if(page==='burndown') window.Burndown?.enter(hint);
  else if(page==='planning') window.Planning?.enter();
  else if(page==='daily-scrum') window.Daily?.enter(hint);
  else if(page==='sprint-retrospective') window.Retro?.enter();
  else if(page==='sprint-review') window.Review?.enter();
  else if(page==='okrs') window.Okrs?.enter(hint);
  else if(page==='scrum-indicators') window.ScrumIndicators?.enter();
  else if(page==='users') window.Users?.enter();
  else if(page==='settings') window.enterMondaySettings?.();
  if(page==='carousel') scheduleMondayRefresh();
  if((previousPage==='bombeiro'&&page!=='bombeiro')||(previousPage==='sprint-panel'&&page!=='sprint-panel')||(previousPage==='carousel'&&page!=='carousel')) scheduleMondayRefresh();
}
function setActiveNav(id){
  document.querySelectorAll('.nav-item').forEach(e=>{e.classList.remove('active');e.removeAttribute('aria-current');});
  const ni=document.getElementById(id);
  if(ni){ni.classList.add('active');ni.setAttribute('aria-current','page');}
  // Tela de um grupo (ex.: Gerenciamento Ágil): o grupo abre e o título dele fica marcado.
  document.querySelectorAll('.nav-group').forEach(group=>{
    const inside=Boolean(ni&&group.contains(ni));
    group.classList.toggle('has-active',inside);
    if(inside) toggleNavGroup(group,true);
  });
}
/** Abre ou fecha um grupo do menu lateral; a escolha fica guardada no navegador. */
function toggleNavGroup(group,open){
  const items=group.querySelector('.nav-sub'), toggle=group.querySelector('.nav-group-toggle');
  const next=open??items.hidden;
  items.hidden=!next;
  toggle.setAttribute('aria-expanded',String(next));
  group.classList.toggle('open',next);
  try{localStorage.setItem(`sprint-metrics-nav-${group.id}`,next?'1':'0');}catch{}
}
document.addEventListener('DOMContentLoaded',()=>{
  document.querySelectorAll('.nav-group').forEach(group=>{
    let saved=null;try{saved=localStorage.getItem(`sprint-metrics-nav-${group.id}`);}catch{}
    if(saved==='1') toggleNavGroup(group,true);
  });
});
/** Sprint ativa mais recente: a que contém hoje; sem ela, a última já iniciada; sem datas, a de maior número. */
function defaultSprint(){
  const today=SprintRules.today(), dates=window.MONDAY_SPRINT_DATES||{};
  const started=SPRINTS.filter(s=>dates[s]?.start&&dates[s].start<=today);
  return started.filter(s=>dates[s].end>=today).at(-1)??started.at(-1)??SPRINTS.at(-1)??null;
}
function openSidebar(){document.getElementById('sidebar').classList.add('open');document.getElementById('overlay').classList.add('open');}
/** Fecha a gaveta (mobile) e recolhe o menu expandido (desktop) até o mouse sair dele. */
function dismissSidebar(){
  const sidebar=document.getElementById('sidebar');
  sidebar.classList.remove('open');
  document.getElementById('overlay').classList.remove('open');
  if(sidebar.matches(':hover,:has(:focus-visible)')) sidebar.classList.add('suppressed');
}
function initSprintNav(){
  const sprintSel=document.getElementById('sprintSel');
  sprintSel.replaceChildren(...[...SPRINTS].reverse().map(s=>new Option(`Sprint ${s}`,String(s))));
  if(currentSprint!==null) sprintSel.value=String(currentSprint);
  // raw filters: as opções são refeitas a cada sincronização, mantendo o que estava selecionado.
  if(RAW_IS_BOARD) return;
  const rsp=document.getElementById('rawSpSel');
  rsp.length=1;
  [...SPRINTS].reverse().forEach(s=>rsp.appendChild(new Option(`Sprint ${s}`,String(s))));
  buildRawFilters();
}
/** Filtro com várias opções marcáveis; o resumo mostra o que está selecionado. */
function renderMultiSelect(id,{label,all,search=false,selected,options}){
  const box=document.getElementById(id);
  const values=new Set(options.map(o=>o.value));
  [...selected].forEach(v=>{if(!values.has(v)) selected.delete(v);});
  const summary=()=>{
    const chosen=options.filter(o=>selected.has(o.value)).map(o=>o.label);
    box.classList.toggle('on',chosen.length>0);
    box.querySelector('summary').textContent=!chosen.length?all:chosen.length<=2?`${label}: ${chosen.join(', ')}`:`${label}: ${chosen.length} selecionados`;
  };
  box.innerHTML=`<summary></summary><div class="msel-pop">
      ${search?`<input type="search" placeholder="Buscar ${esc(label.toLowerCase())}..." aria-label="Buscar ${esc(label.toLowerCase())}">`:''}
      <div class="msel-list">${options.map(o=>`<label><input type="checkbox" value="${esc(o.value)}" ${selected.has(o.value)?'checked':''}>${esc(o.label)}</label>`).join('')||'<span class="td-empty">Nenhuma opção</span>'}</div>
      <div class="msel-foot"><button type="button" data-clear>Limpar</button><button type="button" data-done>Fechar</button></div>
    </div>`;
  summary();
  box.querySelector('input[type=search]')?.addEventListener('input',e=>{
    const q=e.target.value.toLowerCase();
    box.querySelectorAll('.msel-list label').forEach(l=>{l.hidden=!l.textContent.toLowerCase().includes(q);});
  });
  box.querySelector('.msel-list').addEventListener('change',e=>{
    if(e.target.checked) selected.add(e.target.value); else selected.delete(e.target.value);
    summary(); renderRaw();
  });
  box.querySelector('[data-clear]').onclick=()=>{selected.clear();box.querySelectorAll('.msel-list input').forEach(i=>{i.checked=false;});summary();renderRaw();};
  box.querySelector('[data-done]').onclick=()=>{box.open=false;};
}
document.addEventListener('click',e=>{document.querySelectorAll('details.msel[open]').forEach(d=>{if(!d.contains(e.target)) d.open=false;});});

// ── DASHBOARD ─────────────────────────────────────────────────────────────────
/** Limpa a visualização anterior quando a última task sai da consulta e a restaura quando os dados voltam. */
function indicatorsEmptyState(page,empty){
  const root=document.getElementById(`page-${page}`);
  root.querySelector('[data-indicators-empty]').hidden=!empty;
  root.querySelector('[data-indicators-content]').hidden=empty;
  if(!empty) return false;
  root.querySelectorAll('canvas').forEach(canvas=>{
    charts[canvas.id]?.destroy();
    delete charts[canvas.id];
  });
  root.querySelectorAll('.kpi-grid,#sprint-table-wrap').forEach(node=>node.replaceChildren());
  return true;
}
function renderDashboard(){
  if(indicatorsEmptyState('dashboard',!SPRINTS.length)) return;
  const all=DATA.filter(x=>x.Sprint&&!SprintRules.isRemoved(x.Status));
  // Os mesmos indicadores da tela Sprints, sobre os cards de todas as sprints, com descrição e lista de tasks.
  const m=metricsOf(DATA.filter(x=>x.Sprint));
  const kpis=sprintKpis(m);
  kpis[0].sub=`${SPRINTS.length} sprints · média ${Math.round(m.tot/SPRINTS.length)}/sprint · ${m.planned} planejados · ${m.unplanned} não planejados · ${m.support} suporte · ${m.removed} retirados do escopo`;
  renderKpiGrid(document.getElementById('dash-kpis'),kpis,m,{scope:`Todas as sprints (${sprintRangeLabel()})`,showSprint:true});
  const L=SPRINTS.map(s=>`S${s}`);
  const spMs=SPRINTS.map(s=>spMetrics(s));
  /** Gráfico em %: ao passar o mouse, o ponto da sprint mostra também a conta (ex.: 12 de 27 implementados). */
  const pctOpts=(describe,yRange=null)=>{
    const base=bOpts('%');
    return {...base,scales:yRange?{...base.scales,y:{...base.scales.y,...yRange}}:base.scales,
      plugins:{...base.plugins,tooltip:{callbacks:{label:c=>`${c.dataset.label||''}: ${c.parsed.y}%`,
        afterLabel:c=>c.datasetIndex===0?describe(spMs[c.dataIndex]):''}}}};
  };
  // Charts entrega
  mk('cConclusion',{type:'line',data:{labels:L,datasets:[
    {label:'Conclusão (%)',data:spMs.map(m=>m.conclusao),borderColor:'#1d6ef5',backgroundColor:'rgba(29,110,245,.07)',fill:true,tension:.4,pointBackgroundColor:'#1d6ef5',pointBorderColor:'#fff',pointRadius:5,pointBorderWidth:2},
    {label:'Meta (90%)',data:SPRINTS.map(()=>90),borderColor:'#dc2626',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
  ]},options:pctOpts(m=>`${m.done} de ${m.tot} itens implementados`,{min:0,max:100})});
  // Mesma divisão do indicador Total de Itens: planejados e não planejados fora do suporte, mais o suporte. Ao lado da
  // pilha, em barra própria, quantos itens da sprint vieram de sprints anteriores (a Taxa de Arrastamento em números).
  const volumeBase=bOpts();
  mk('cVolume',{type:'bar',data:{labels:L,datasets:[
    {label:'Planejado',data:spMs.map(m=>m.planned),backgroundColor:'rgba(29,110,245,.7)',borderRadius:4,stack:'s'},
    {label:'Não Planejado',data:spMs.map(m=>m.unplanned),backgroundColor:'rgba(220,38,38,.6)',borderRadius:4,stack:'s'},
    {label:'Suporte',data:spMs.map(m=>m.support),backgroundColor:'rgba(8,145,178,.65)',borderRadius:4,stack:'s'},
    {label:'Vieram de sprints anteriores',data:spMs.map(m=>m.drag),backgroundColor:'rgba(124,58,237,.6)',borderRadius:4,stack:'arrastados'},
  ]},options:{...volumeBase,interaction:{mode:'index',intersect:false},scales:{...volumeBase.scales,x:{...volumeBase.scales.x,stacked:true},y:{...volumeBase.scales.y,stacked:true}},
    plugins:{...volumeBase.plugins,tooltip:{callbacks:{label:c=>`${c.dataset.label}: ${c.parsed.y} (${pct(c.parsed.y,spMs[c.dataIndex].tot)}%)`,
      footer:items=>`Total: ${spMs[items[0].dataIndex].tot} itens`}}}}});
  renderVolumeHours(spMs);
  mk('cDrag',{type:'bar',data:{labels:L,datasets:[
    {label:'Arrastamento (%)',data:spMs.map(m=>m.arrastPct),backgroundColor:spMs.map(m=>m.arrastPct>25?'rgba(220,38,38,.7)':'rgba(124,58,237,.6)'),borderRadius:4},
    {label:'Meta (25%)',data:SPRINTS.map(()=>25),type:'line',borderColor:'#d97706',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
  ]},options:pctOpts(m=>`${m.drag} de ${m.tot} itens vieram de sprints anteriores`)});
  mk('cAdher',{type:'line',data:{labels:L,datasets:[
    {label:'Cobertura de estimativa (%)',data:spMs.map(m=>m.aderencia),borderColor:'#0d9488',backgroundColor:'rgba(13,148,136,.07)',fill:true,tension:.4,pointBackgroundColor:'#0d9488',pointBorderColor:'#fff',pointRadius:5,pointBorderWidth:2},
    {label:'Meta (90%)',data:SPRINTS.map(()=>90),borderColor:'#dc2626',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
  ]},options:pctOpts(m=>`${m.withEst} de ${m.tot} itens com estimativa`,{min:0,max:100})});
  // Charts qualidade
  mk('cRework',{type:'bar',data:{labels:L,datasets:[
    {label:'Retrabalho (%)',data:spMs.map(m=>m.reworkPct),backgroundColor:spMs.map(m=>m.reworkPct>10?'rgba(220,38,38,.7)':'rgba(124,58,237,.6)'),borderRadius:4},
    {label:'Meta (10%)',data:SPRINTS.map(()=>10),type:'line',borderColor:'#d97706',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
  ]},options:pctOpts(m=>`${m.rework} de ${m.tot} itens com retrabalho`)});
  mk('cBugs',{type:'bar',data:{labels:L,datasets:[
    {label:'Bugs em produção',data:SPRINTS.map(s=>filtSp(s).filter(x=>x.BugProducao).length),backgroundColor:SPRINTS.map(s=>filtSp(s).filter(x=>x.BugProducao).length>0?'rgba(220,38,38,.7)':'rgba(22,163,74,.5)'),borderRadius:4},
  ]},options:{...bOpts('',0)}});
  mk('cValor',{type:'bar',data:{labels:L,datasets:[
    {label:'Melhorias',data:SPRINTS.map(s=>filtSp(s).filter(x=>x.ValorAgregado).length),backgroundColor:'rgba(13,148,136,.7)',borderRadius:4},
  ]},options:{...bOpts('',0)}});
  mk('cClean',{type:'line',data:{labels:L,datasets:[
    {label:'Escopo limpo (%)',data:spMs.map(m=>m.cleanPct),borderColor:'#059669',backgroundColor:'rgba(5,150,105,.07)',fill:true,tension:.4,pointBackgroundColor:'#059669',pointBorderColor:'#fff',pointRadius:5,pointBorderWidth:2},
    {label:'Meta (60%)',data:SPRINTS.map(()=>60),borderColor:'#dc2626',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
  ]},options:pctOpts(m=>`${m.cleanScope} de ${m.planned+m.unplanned} itens planejados (sem suporte)`,{min:0,max:100})});
  mk('cEpicLoad',{type:'bar',data:{labels:L,datasets:[
    {label:'Tasks de épico (%)',data:spMs.map(m=>m.epicPct),backgroundColor:'rgba(217,119,6,.6)',borderRadius:4},
  ]},options:pctOpts(m=>`${m.epicItems} de ${m.tot} itens ligados a épicos`)});
  // Composição
  const typeMap={};
  all.forEach(x=>{typeMap[x.Tipo]=(typeMap[x.Tipo]||0)+1;});
  const tEntries=Object.entries(typeMap).sort((a,b)=>b[1]-a[1]);
  mk('cType',{type:'doughnut',data:{labels:tEntries.map(x=>x[0]),datasets:[{data:tEntries.map(x=>x[1]),backgroundColor:PAL,borderWidth:2,borderColor:'#fff'}]},options:donutOpts()});
  const onlyBug=all.filter(x=>x.BugProducao&&!x.Retrabalho).length;
  const onlyRework=all.filter(x=>x.Retrabalho&&!x.BugProducao).length;
  const both=all.filter(x=>x.BugProducao&&x.Retrabalho).length;
  const cleanAll=all.filter(x=>!x.BugProducao&&!x.Retrabalho).length;
  mk('cQuality',{type:'doughnut',data:{labels:['Limpos','Retrabalho','Bug produção','Ambos'],datasets:[{data:[cleanAll,onlyRework,onlyBug,both],backgroundColor:['#059669','#d97706','#dc2626','#7c3aed'],borderWidth:2,borderColor:'#fff'}]},options:donutOpts()});
}

/** Horas do gráfico Volume por Sprint em horas: reais (apontadas) ou estimadas; a escolha fica salva no navegador. */
let volumeHoursKind=(()=>{try{return localStorage.getItem('yuv.dashboard.volumeHours')==='EstH'?'EstH':'RealH';}catch{return 'RealH';}})();
function chooseVolumeHours(kind){
  volumeHoursKind=kind;
  try{localStorage.setItem('yuv.dashboard.volumeHours',kind);}catch{}
  renderVolumeHours(SPRINTS.map(s=>spMetrics(s)));
}
/** Mesma divisão do Volume por Sprint, somando as horas de cada parte em vez de contar os cards. */
function renderVolumeHours(spMs){
  const field=volumeHoursKind,word=field==='RealH'?'reais':'estimadas';
  document.querySelectorAll('#volume-hours-kind [data-kind]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.kind===field)));
  document.getElementById('volume-hours-sub').textContent=`horas ${word} de planejados, não planejados e suporte · ao lado, as dos itens vindos de sprints anteriores`;
  const hours=rows=>f1(rows.reduce((sum,x)=>sum+toNum(x[field]),0));
  const parts=spMs.map(m=>({planned:hours(m.lists.planned),unplanned:hours(m.lists.unplanned),support:hours(m.lists.support),drag:hours(m.lists.drag),
    total:hours(m.lists.tot),missing:m.lists.tot.filter(x=>!(toNum(x[field])>0)).length,tot:m.tot}));
  const base=bOpts('h');
  const h=v=>`${v.toLocaleString('pt-BR',{maximumFractionDigits:1})}h`;
  mk('cVolumeHours',{type:'bar',data:{labels:SPRINTS.map(s=>`S${s}`),datasets:[
    {label:'Planejado',data:parts.map(p=>p.planned),backgroundColor:'rgba(29,110,245,.7)',borderRadius:4,stack:'s'},
    {label:'Não Planejado',data:parts.map(p=>p.unplanned),backgroundColor:'rgba(220,38,38,.6)',borderRadius:4,stack:'s'},
    {label:'Suporte',data:parts.map(p=>p.support),backgroundColor:'rgba(8,145,178,.65)',borderRadius:4,stack:'s'},
    {label:'Vieram de sprints anteriores',data:parts.map(p=>p.drag),backgroundColor:'rgba(124,58,237,.6)',borderRadius:4,stack:'arrastados'},
  ]},options:{...base,interaction:{mode:'index',intersect:false},scales:{...base.scales,x:{...base.scales.x,stacked:true},y:{...base.scales.y,stacked:true}},
    plugins:{...base.plugins,tooltip:{callbacks:{label:c=>`${c.dataset.label}: ${h(c.parsed.y)} (${pct(c.parsed.y,parts[c.dataIndex].total)}%)`,
      // Cards sem horas preenchidas não entram na soma: o rodapé avisa quantos são, para não ler o total como completo.
      footer:items=>{const p=parts[items[0].dataIndex];return [`Total: ${h(p.total)} ${word}`,p.missing?`${p.missing} de ${p.tot} itens sem horas ${word}`:''].filter(Boolean);}}}}}});
}

// ── SPRINT PAGE ───────────────────────────────────────────────────────────────
/**
 * O que cada indicador apresenta, como é calculado e quais tasks lista ao clicar. Valem para uma sprint (tela Sprints)
 * e para todas (Dashboard). Cancelado, Descontinuado e Despriorizado ficam fora de todos os indicadores.
 */
const KPI_INFO={
  'Total de Itens':{text:'Quantidade de cards da sprint, separada em planejados, não planejados e suporte.',criteria:'Todos os cards com esta sprint no Monday, exceto os retirados do escopo (Cancelado, Descontinuado e Despriorizado).',list:'tot'},
  'Taxa de Conclusão':{text:'Quanto da sprint já foi implementado.',criteria:'Cards com status Implementado ÷ total de itens. Aguardando Deploy e QA - Aprovado ainda não contam. Meta: acima de 90%.',list:'done',listTitle:'Tasks implementadas'},
  'Desenvolvimento Concluído':{text:'Quanto da sprint já saiu do desenvolvimento: entregue ou em QA.',criteria:'Status Implementado, Aguardando Deploy, QA - Testes ou QA - Aprovado ÷ total de itens. QA - Reprovado não conta, porque o card volta ao desenvolvimento.',list:'devFinished',listTitle:'Tasks com desenvolvimento concluído'},
  'Feitos Não Entregues':{text:'Cards prontos que ainda não chegaram em produção.',criteria:'Status Aguardando Deploy ou QA - Aprovado.',list:'waiting'},
  'Em Teste':{text:'Cards que estão com o QA agora.',criteria:'Status QA - Testes, QA - Reprovado ou QA - Aprovado, a mesma coluna "Em teste" dos painéis.',list:'inTest',listTitle:'Tasks em teste'},
  'Não Entregues':{text:'Cards que ainda exigem trabalho do time nesta sprint.',criteria:'Tudo que não está Implementado, Aguardando Deploy ou QA - Aprovado.',list:'open'},
  'Sprint Planejados':{text:'Trabalho que entrou no planejamento da sprint.',criteria:'Campo Planejada igual a "Planejada" e Tipo diferente de Suporte.',list:'planned'},
  'Sprint Não Planejados':{text:'Trabalho que entrou na sprint fora do planejamento.',criteria:'Tipo diferente de Suporte e campo Planejada diferente de "Planejada" (inclusive vazio). Verde até 20% do total de itens.',list:'unplanned'},
  'Tickets de Suporte':{text:'Demandas de suporte atendidas na sprint.',criteria:'Tipo igual a Suporte, independente do campo Planejada.',list:'support'},
  'Retrabalho':{text:'Cards que precisaram voltar para ajuste.',criteria:'Coluna Retrabalho marcada ÷ total de itens. Meta: abaixo de 10%.',list:'rework'},
  'Índice Escopo Limpo':{text:'Quanto da sprint foi trabalho planejado, e não interrupção.',criteria:'Cards com Planejada igual a "Planejada" ÷ total de itens fora do suporte, independente do status. Suporte fica fora da conta. Meta: acima de 60%.',list:'clean',listTitle:'Tasks planejadas (fora do suporte)'},
  'Taxa de Arrastamento':{text:'Cards que vieram de sprints anteriores.',criteria:'Cards que têm uma cópia "(copy)" inacabada na sprint anterior (a parte que não terminou), ÷ total de itens. Card só desvinculado de uma sprint e vinculado à seguinte não conta. Meta: abaixo de 25%.',list:'drag'},
  'Cobertura de Estimativa':{text:'Cards com tempo estimado preenchido.',criteria:'Tempo estimado maior que zero ÷ total de itens. Meta: acima de 90%.',list:'noEst',listTitle:'Tasks sem estimativa'},
  'Bugs em Produção':{text:'Cards que geraram bug depois do deploy.',criteria:'Coluna Bug Produção marcada. Meta: zero.',list:'bugs'},
  'Melhorias':{text:'Entregas marcadas como melhoria.',criteria:'Coluna Melhorias (antigas Novas Funcionalidades e Valor Agregado) marcada.',list:'valor'},
  'Carga de Épicos':{text:'Quanto da sprint está ligado a épicos.',criteria:'Cards com o campo Épico preenchido ÷ total de itens.',list:'epic'},
};
function showKpiTip(card,info){
  const tip=document.getElementById('kpi-tip');
  tip.innerHTML=`<div>${esc(info.text)}</div><div class="kpi-tip-crit"><b>Critério:</b> ${esc(info.criteria)}</div><div class="kpi-tip-hint">Clique para ver as tasks</div>`;
  tip.hidden=false;
  const r=card.getBoundingClientRect(),w=tip.offsetWidth,h=tip.offsetHeight;
  const left=Math.max(8,Math.min(r.left+r.width/2-w/2,window.innerWidth-w-8));
  const top=r.bottom+8+h>window.innerHeight?r.top-h-8:r.bottom+8;
  tip.style.left=`${left}px`;tip.style.top=`${Math.max(8,top)}px`;
}
function hideKpiTip(){const tip=document.getElementById('kpi-tip');if(tip) tip.hidden=true;}
window.addEventListener('scroll',hideKpiTip,true);
/** Tasks de um indicador. O nome abre o detalhe do card aqui mesmo (ou o Monday, para quem não acessa a tela Tarefas). */
function openKpiModal(label,info,items,{scope,showSprint=false}){
  const modal=document.getElementById('kpi-modal');
  const title=info.listTitle||label;
  modal.innerHTML=`<div class="kpi-modal-head">
      <div><div class="kpi-modal-title">${esc(title)} <span class="tcnt">${items.length}</span></div><div class="kpi-modal-sub">${esc(scope)} · ${esc(info.criteria)}</div></div>
      <button type="button" class="kpi-modal-close" aria-label="Fechar" onclick="document.getElementById('kpi-modal').close()">✕</button>
    </div>
    <div class="kpi-modal-body"></div>`;
  const hours=v=>{const n=parseFloat(String(v??'').replace(',','.'));return Number.isFinite(n)&&n>0?n:null;};
  KpiTable.render(modal.querySelector('.kpi-modal-body'),{rows:items,columns:[
    {label:'Item',html:x=>`<span title="${esc(x.Nome)}">${ItemDetail.link({id:x.Id,name:x.Nome,url:x.Url})}</span>`,value:x=>x.Nome},
    showSprint&&{label:'Sprint',html:x=>`S${esc(x.Sprint)}`,className:'cm',value:x=>`Sprint ${x.Sprint}`,sort:x=>Number(x.Sprint)||0,filter:true},
    {label:'Responsável',html:x=>esc(x.Responsavel)||'—',className:'cm',value:x=>x.Responsavel,filter:devPeople,empty:'Sem responsável'},
    {label:'Status',html:x=>stBadge(x.Status),value:x=>x.Status,filter:true,empty:'Sem status'},
    {label:'Tipo',html:x=>`<span class="b bo">${esc(x.Tipo)||'—'}</span>`,value:x=>x.Tipo,filter:true,empty:'Sem tipo'},
    {label:'Planejada',html:x=>esc(x.Planejada)||'—',className:'cm',value:x=>x.Planejada,filter:true,empty:'Vazio'},
    {label:'Prioridade',html:x=>prioBadge(x.Prioridade),value:x=>x.Prioridade,sort:x=>KpiTable.priorityRank(x.Prioridade),filter:true,empty:'Sem prioridade'},
    {label:'Est(h)',html:x=>x.EstH||'—',className:'cm',value:x=>x.EstH,sort:x=>hours(x.EstH)},
    {label:'Real(h)',html:x=>x.RealH||'—',className:'cm',value:x=>x.RealH,sort:x=>hours(x.RealH)},
  ].filter(Boolean)});
  modal.showModal();
}
/**
 * Cartões de indicadores, os mesmos na tela Sprints e no Dashboard. Com a sprint anterior (prevM), cada um mostra a
 * tendência em relação a ela.
 */
function sprintKpis(m,prevM=null,prevSp=null){
  return [
    {lbl:'Total de Itens',val:m.tot,sub:`${m.planned} planejados · ${m.unplanned} não planejados · ${m.support} suporte · ${m.removed} retirados do escopo`,cls:'neutral',trend:null},
    {lbl:'Taxa de Conclusão',val:`${m.conclusao}%`,sub:`${m.done}/${m.tot} · meta >90%`,cls:m.conclusao>=90?'green':'red',trend:prevM?trendHtml(m.conclusao,prevM.conclusao,true):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Desenvolvimento Concluído',val:`${m.devFinishedPct}%`,sub:`${m.devFinished}/${m.tot} · implementados + em QA`,cls:'blue',trend:prevM?trendHtml(m.devFinishedPct,prevM.devFinishedPct,true):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Feitos Não Entregues',val:m.waiting,sub:`Aguardando Deploy ou QA aprovado`,cls:prevM?(m.waiting<=prevM.waiting?'green':'red'):'neutral',trend:prevM?trendHtml(m.waiting,prevM.waiting,false):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Em Teste',val:m.inTest,sub:`${m.inTest-m.inTestRejected-m.inTestApproved} em testes · ${m.inTestRejected} reprovados · ${m.inTestApproved} aprovados`,cls:'blue',trend:prevM?trendHtml(m.inTest,prevM.inTest,false):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Não Entregues',val:m.open,sub:`itens em aberto`,cls:prevM?(m.open<=prevM.open?'green':'red'):'neutral',trend:prevM?trendHtml(m.open,prevM.open,false):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Sprint Planejados',val:m.planned,sub:`${m.plannedDone}/${m.planned} implementados · sem suporte`,cls:'neutral',trend:prevM?trendHtml(m.planned,prevM.planned,true):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Sprint Não Planejados',val:m.unplanned,sub:`${m.unplannedDone}/${m.unplanned} implementados · ${m.unplannedCrit} críticos · ${m.unplannedBug} bugs · sem suporte`,cls:m.unplannedPct<=20?'green':'red',trend:prevM?trendHtml(m.unplanned,prevM.unplanned,false):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Tickets de Suporte',val:m.support,sub:`${m.supportDone}/${m.support} implementados`,cls:'neutral',trend:prevM?trendHtml(m.support,prevM.support,false):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Retrabalho',val:`${m.reworkPct}%`,sub:`${m.rework} itens · meta <10%`,cls:m.reworkPct<=10?'green':'red',trend:prevM?trendHtml(m.reworkPct,prevM.reworkPct,false):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Índice Escopo Limpo',val:`${m.cleanPct}%`,sub:`${m.cleanScope} de ${m.planned+m.unplanned} planejados · sem suporte · meta >60%`,cls:m.cleanPct>=60?'green':'red',trend:prevM?trendHtml(m.cleanPct,prevM.cleanPct,true):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Taxa de Arrastamento',val:`${m.arrastPct}%`,sub:`${m.drag} itens · meta <25%`,cls:m.arrastPct<=25?'green':'red',trend:prevM?trendHtml(m.arrastPct,prevM.arrastPct,false):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Cobertura de Estimativa',val:`${m.aderencia}%`,sub:`${m.withEst}/${m.tot} itens com estimativa · meta >90%`,cls:m.aderencia>=90?'green':'red',trend:prevM?trendHtml(m.aderencia,prevM.aderencia,true):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Bugs em Produção',val:m.bugs,sub:m.bugs===0?'nenhum bug registrado':'itens com bug após deploy',cls:m.bugs===0?'green':'red',trend:prevM?trendHtml(m.bugs,prevM.bugs,false):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Melhorias',val:m.valor,sub:`itens de melhoria`,cls:'blue',trend:prevM?trendHtml(m.valor,prevM.valor,true):null,meta:prevSp?`vs sprint ${prevSp}`:null},
    {lbl:'Carga de Épicos',val:`${m.epicPct}%`,sub:`${m.epicItems} tasks${m.epicDone?` · ${m.epicDone} épico(s) concluído(s)`:''}`,cls:'neutral',trend:prevM?trendHtml(m.epicPct,prevM.epicPct,false):null,meta:prevSp?`vs sprint ${prevSp}`:null},
  ];
}
/** Desenha os cartões com a descrição no hover e, ao clicar, a lista das tasks de cada indicador. */
function renderKpiGrid(grid,kpis,m,modalOptions){
  grid.innerHTML='';
  kpis.forEach(k=>{
    const info=KPI_INFO[k.lbl];
    const div=document.createElement('div');div.className=`kpi ${k.cls}${info?' kpi-clickable':''}`;
    const valFs=String(k.val).length>8?'font-size:18px':'';
    div.innerHTML=`<div class="kpi-accent"></div><div class="kpi-label">${k.lbl}</div><div class="kpi-val" style="${valFs}">${k.val}</div><div class="kpi-sub">${k.sub}</div>${k.trend||''}${k.meta&&k.trend?`<div class="kpi-meta">${k.meta}</div>`:''}`;
    if(info){
      const open=()=>{hideKpiTip();openKpiModal(k.lbl,info,m.lists[info.list]||[],modalOptions);};
      div.tabIndex=0;div.setAttribute('role','button');div.setAttribute('aria-label',`${k.lbl}: ${info.text} Clique para ver as tasks.`);
      div.addEventListener('mouseenter',()=>showKpiTip(div,info));
      div.addEventListener('mouseleave',hideKpiTip);
      div.addEventListener('click',open);
      div.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();open();}});
    }
    grid.appendChild(div);
  });
}
function renderSprint(sp){
  if(indicatorsEmptyState('sprint',!SPRINTS.includes(sp))) return;
  const d=filtSp(sp);
  const m=spMetrics(sp);
  const prevSp=SPRINTS[SPRINTS.indexOf(sp)-1]||null;
  const prevM=prevSp?spMetrics(prevSp):null;
  renderKpiGrid(document.getElementById('sprint-kpis'),sprintKpis(m,prevM,prevSp),m,{scope:`Sprint ${sp}`});
  // Charts composição
  const stMap={};d.forEach(x=>{stMap[x.Status]=(stMap[x.Status]||0)+1;});
  const stColors={'Implementado':'#059669','Aguardando Deploy':'#1d6ef5','QA - Testes':'#7c3aed','QA - Reprovado':'#dc2626','Em progresso':'#d97706','Pronto para começar':'#94a3b8','Parado':'#dc2626','Próx. Sprint':'#64748b','Limitação Externa':'#dc2626','Descontinuado':'#ef4444'};
  const stE=Object.entries(stMap).sort((a,b)=>b[1]-a[1]);
  mk('sStatus',{type:'doughnut',data:{labels:stE.map(x=>x[0]),datasets:[{data:stE.map(x=>x[1]),backgroundColor:stE.map(x=>stColors[x[0]]||'#94a3b8'),borderWidth:2,borderColor:'#fff'}]},options:donutOpts()});
  const tpMap={};d.forEach(x=>{tpMap[x.Tipo]=(tpMap[x.Tipo]||0)+1;});
  const tpE=Object.entries(tpMap).sort((a,b)=>b[1]-a[1]);
  mk('sType',{type:'doughnut',data:{labels:tpE.map(x=>x[0]),datasets:[{data:tpE.map(x=>x[1]),backgroundColor:PAL,borderWidth:2,borderColor:'#fff'}]},options:donutOpts()});
  const prMap={};d.forEach(x=>{prMap[x.Prioridade]=(prMap[x.Prioridade]||0)+1;});
  const prOrd=['Crítica','Alta','Média','Baixa'];
  const prCol={'Crítica':'#dc2626','Alta':'#f97316','Média':'#1d6ef5','Baixa':'#94a3b8'};
  const prE=prOrd.filter(p=>prMap[p]).map(p=>[p,prMap[p]]);
  mk('sPriority',{type:'doughnut',data:{labels:prE.map(x=>x[0]),datasets:[{data:prE.map(x=>x[1]),backgroundColor:prE.map(x=>prCol[x[0]]),borderWidth:2,borderColor:'#fff'}]},options:donutOpts()});
  const planCount=d.filter(x=>x.Planejada==='Planejada').length;
  const nplanCount=d.filter(x=>x.Planejada==='Não Planejado').length;
  // Cards sem a coluna preenchida entram como "Sem informação", para a soma bater com o total da sprint.
  const unknownPlanCount=d.length-planCount-nplanCount;
  const planE=[['Planejado',planCount,'#1d6ef5'],['Não Planejado',nplanCount,'#dc2626'],['Sem informação',unknownPlanCount,'#94a3b8']].filter((x,i)=>i<2||x[1]>0);
  mk('sPlanned',{type:'doughnut',data:{labels:planE.map(x=>x[0]),datasets:[{data:planE.map(x=>x[1]),backgroundColor:planE.map(x=>x[2]),borderWidth:2,borderColor:'#fff'}]},options:donutOpts()});
  // Épicos
  const epicMap={};
  d.filter(x=>x.Epico).forEach(x=>{epicMap[x.Epico]=(epicMap[x.Epico]||0)+1;});
  const eE=Object.entries(epicMap).sort((a,b)=>b[1]-a[1]);
  if(eE.length){
    mk('sEpicos',{type:'bar',data:{labels:eE.map(x=>x[0]),datasets:[{label:'Tasks',data:eE.map(x=>x[1]),backgroundColor:'rgba(217,119,6,.7)',borderRadius:4}]},options:{...hbarOpts(),layout:{padding:{right:24}},plugins:{legend:{display:false},valueLabels:{display:true}}}});
  } else {
    document.getElementById('sEpicos')?.parentElement?.parentElement?.classList.add('nd');
    document.getElementById('sEpicos')?.parentElement?.parentElement?.querySelector('.card-head')?.remove();
    if(document.getElementById('sEpicos')) document.getElementById('sEpicos').parentElement.innerHTML='<div class="nd">Nenhum item de épico nesta sprint</div>';
  }
  // Devs
  const devMap={};
  const devDone={};
  d.forEach(x=>{
    devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p)).forEach(p=>{
      devMap[p]=(devMap[p]||0)+1;
      if(SprintRules.isDone(x.Status)) devDone[p]=(devDone[p]||0)+1;
    });
  });
  const devNames=Object.keys(devMap).sort((a,b)=>devMap[b]-devMap[a]);
  mk('sDev',{type:'bar',data:{labels:devNames.map(n=>n.split(' ')[0]),datasets:[
    {label:'Total',data:devNames.map(n=>devMap[n]),backgroundColor:'rgba(29,110,245,.3)',borderRadius:3},
    {label:'Implementados',data:devNames.map(n=>devDone[n]||0),backgroundColor:'rgba(5,150,105,.7)',borderRadius:3},
  ]},options:{...bOpts(),layout:{padding:{top:14}},plugins:{legend:{labels:{color:'#64748b',font:FONT,boxWidth:12}},valueLabels:{display:true},
    tooltip:{callbacks:{afterBody:items=>{const n=devNames[items[0]?.dataIndex];return n?`${devDone[n]||0} de ${devMap[n]} implementados (${pct(devDone[n]||0,devMap[n])}%)`:'';}}}}}});
  renderSprintTable(d);
}
function renderSprintTable(d){
  let activeFilters=new Set();
  const wrap=document.getElementById('sprint-table-wrap');
  wrap.innerHTML=`<div class="tbar">
    <span class="tbar-title">Itens</span><span class="tcnt">${d.length}</span>
    <div class="tfilters">
      <button class="tfbtn" id="sf-val" onclick="spFilterToggle('val')">★ Melhorias</button>
      <button class="tfbtn" id="sf-epic" onclick="spFilterToggle('epic')">◈ Épico</button>
      <button class="tfbtn" id="sf-bug" onclick="spFilterToggle('bug')">🐛 Bug prod.</button>
    </div>
    <input class="tsrch" type="text" id="sp-search" placeholder="Buscar..." oninput="spFilterRender()" style="margin-left:auto">
  </div>
  <div class="tscroll"><table><thead><tr>
    <th>Item</th><th>Responsável</th><th>Status</th><th>Tipo</th><th>Prioridade</th><th>Épico</th><th>Est(h)</th><th>Real(h)</th><th>Retrab.</th><th>Bug Prod.</th><th>Melhorias</th>
  </tr></thead><tbody id="sp-body"></tbody></table></div>`;
  window._spItems=d;
  window._spFilters=new Set();
  window.spFilterToggle=function(f){
    if(window._spFilters.has(f)) window._spFilters.delete(f); else window._spFilters.add(f);
    document.getElementById('sf-'+f)?.classList.toggle('active',window._spFilters.has(f));
    spFilterRender();
  };
  spFilterRender();
}
function spFilterRender(){
  const q=(document.getElementById('sp-search')?.value||'').toLowerCase();
  const f=window._spFilters||new Set();
  let rows=window._spItems||[];
  if(f.has('val')) rows=rows.filter(x=>x.ValorAgregado);
  if(f.has('epic')) rows=rows.filter(x=>x.Epico);
  if(f.has('bug')) rows=rows.filter(x=>x.BugProducao);
  if(q) rows=rows.filter(x=>x.Nome.toLowerCase().includes(q)||x.Responsavel.toLowerCase().includes(q));
  const tbody=document.getElementById('sp-body');
  if(!tbody) return;
  tbody.innerHTML=rows.map(x=>`<tr>
    <td title="${esc(x.Nome)}">${esc(x.Nome)}</td>
    <td class="cm">${esc(devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p))[0]?.split(' ')[0]||x.Responsavel.split(' ')[0])}</td>
    <td>${stBadge(x.Status)}</td>
    <td><span class="b bo">${esc(x.Tipo)}</span></td>
    <td>${prioBadge(x.Prioridade)}</td>
    <td>${epicBadge(x.Epico)}</td>
    <td class="cm">${x.EstH||'—'}</td>
    <td class="cm">${x.RealH||'—'}</td>
    <td>${boolBadge(x.Retrabalho)}</td>
    <td>${bugBadge(x.BugProducao)}</td>
    <td>${boolBadge(x.ValorAgregado,'★')}</td>
  </tr>`).join('')||'<tr><td colspan="11" class="nd">Nenhum item</td></tr>';
}

// ── ÉPICOS PAGE ───────────────────────────────────────────────────────────────
function renderEpicos(){
  const epicData=EPICOS_LIST.map(ep=>{
    const items=DATA.filter(x=>x.Epico===ep);
    const done=DATA.filter(x=>x.Tipo==='Épico'&&SprintRules.isDone(x.Status)&&x.Epico===ep);
    const hours=items.reduce((s,x)=>s+(x.RealH||0),0);
    const sprints=[...new Set(items.map(x=>x.Sprint))].filter(Boolean).sort();
    return {ep,items,done:done.length,hours:f1(hours),sprints,tot:items.length};
  }).filter(x=>x.tot>0);
  const grid=document.getElementById('epicos-cards');
  grid.innerHTML='';
  epicData.forEach(e=>{
    const div=document.createElement('div');div.className='epic-card';
    div.innerHTML=`<div class="epic-name">${esc(e.ep)}<span class="epic-status ${e.done?'epic-done':'epic-wip'}">${e.done?'Concluído':'Em andamento'}</span></div>
      <div class="epic-stats">
        <div class="epic-stat"><div class="epic-stat-val">${e.tot}</div><div class="epic-stat-lbl">tasks</div></div>
        <div class="epic-stat"><div class="epic-stat-val">${e.hours}h</div><div class="epic-stat-lbl">horas investidas</div></div>
        <div class="epic-stat" style="grid-column:1/-1"><div class="epic-stat-val" style="font-size:13px;font-weight:500">S${e.sprints.join(' · S')}</div><div class="epic-stat-lbl">sprints envolvidas</div></div>
      </div>`;
    grid.appendChild(div);
  });
  // Charts
  mk('eHours',{type:'bar',data:{labels:epicData.map(x=>x.ep),datasets:[{label:'Horas reais',data:epicData.map(x=>x.hours),backgroundColor:PAL.slice(0,epicData.length).map(c=>c+'bb'),borderRadius:4}]},options:{...hbarOpts('h'),plugins:{legend:{display:false}}}});
  mk('ePerSprint',{type:'bar',data:{
    labels:SPRINTS.map(s=>`S${s}`),
    datasets:epicData.map((e,i)=>({label:e.ep,data:SPRINTS.map(s=>{const tot=filtSp(s).length;const ep=DATA.filter(x=>x.Sprint===s&&x.Epico===e.ep).length;return tot>0?Math.round(ep/tot*100):0;}),backgroundColor:PAL[i%PAL.length]+'99',borderRadius:3,stack:'s'}))
  },options:{...bOpts('%'),scales:{...bOpts('%').scales,x:{...bOpts('%').scales.x,stacked:true},y:{...bOpts('%').scales.y,stacked:true,max:100}},plugins:{legend:{labels:{color:'#64748b',font:FONT,boxWidth:12}}}}});
  // Table
  const allEp=DATA.filter(x=>x.Epico).sort((a,b)=>a.Sprint-b.Sprint);
  let activeEpic='all';
  const wrap=document.getElementById('epicos-table-wrap');
  wrap.innerHTML=`<div class="tbar">
    <span class="tbar-title">Itens de Épico</span><span class="tcnt" id="ep-cnt">${allEp.length}</span>
    <div class="tfilters">
      <button class="tfbtn active" onclick="epFilterSet('all',this)">Todos</button>
      ${epicData.map((e,i)=>`<button class="tfbtn" data-ep-index="${i}">${esc(e.ep)}</button>`).join('')}
    </div>
  </div>
  <div class="tscroll"><table><thead><tr>
    <th>Item</th><th>Épico</th><th>Sprint</th><th>Status</th><th>Tipo</th><th>Responsável</th><th>Est(h)</th><th>Real(h)</th><th>Retrab.</th><th>Bug Prod.</th>
  </tr></thead><tbody id="ep-body"></tbody></table></div>`;
  window._epItems=allEp;
  document.querySelectorAll('#epicos-table-wrap [data-ep-index]').forEach(btn=>{
    btn.addEventListener('click',()=>window.epFilterSet(epicData[Number(btn.dataset.epIndex)].ep,btn));
  });
  window.epFilterSet=function(val,btn){
    window.activeEpic=val;
    document.querySelectorAll('#epicos-table-wrap .tfbtn').forEach(b=>b.classList.remove('active'));
    btn.classList.add('active');
    epRender();
  };
  epRender();
}
function epRender(){
  const items=window._epItems.filter(x=>window.activeEpic==='all'||x.Epico===window.activeEpic);
  document.getElementById('ep-cnt').textContent=items.length;
  document.getElementById('ep-body').innerHTML=items.map(x=>`<tr>
    <td title="${esc(x.Nome)}">${esc(x.Nome)}</td>
    <td>${epicBadge(x.Epico)}</td>
    <td class="cm">Sprint ${x.Sprint}</td>
    <td>${stBadge(x.Status)}</td>
    <td><span class="b bo">${esc(x.Tipo)}</span></td>
    <td class="cm">${esc(devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p))[0]?.split(' ')[0]||'—')}</td>
    <td class="cm">${x.EstH||'—'}</td>
    <td class="cm">${x.RealH||'—'}</td>
    <td>${boolBadge(x.Retrabalho)}</td>
    <td>${bugBadge(x.BugProducao)}</td>
  </tr>`).join('')||'<tr><td colspan="10" class="nd">Nenhum item</td></tr>';
}
// expose for onclick
window.activeEpic='all';

// ── TIME PAGE ─────────────────────────────────────────────────────────────────
function initTime(){
  timeInited=true;
  const devSel=document.getElementById('timeDevSel');
  DEVS.forEach(d=>{const o=document.createElement('option');o.value=d;o.textContent=d.split(' ')[0]+' '+d.split(' ').slice(-1)[0];devSel.appendChild(o);});
  const spSel=document.getElementById('timeSpSel');
  SPRINTS.forEach(s=>{const o=document.createElement('option');o.value=s;o.textContent=`Sprint ${s}`;spSel.appendChild(o);});
}
function getTimeFilters(){
  return{dev:document.getElementById('timeDevSel').value,sp:document.getElementById('timeSpSel').value};
}
function clearTimeFilters(){
  document.getElementById('timeDevSel').value='all';
  document.getElementById('timeSpSel').value='all';
  renderTime();
}
function renderTime(){
  const{dev,sp}=getTimeFilters();
  document.getElementById('timeClear').style.display=(dev!=='all'||sp!=='all')?'flex':'none';
  let rows=DATA.filter(x=>x.Sprint&&!devPeople(x).every(p=>SprintRules.isExcludedPerson(p)));
  if(sp!=='all') rows=rows.filter(x=>x.Sprint===parseInt(sp));
  if(dev!=='all'){
    document.getElementById('time-overview').style.display='none';
    document.getElementById('time-individual').style.display='';
    renderTimeIndividual(dev,rows,sp);
  } else {
    document.getElementById('time-overview').style.display='';
    document.getElementById('time-individual').style.display='none';
    renderTimeOverview(rows);
  }
}
function devStats(dev,rows){
  const items=rows.filter(x=>devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p)).includes(dev));
  const tot=items.length;
  const done=items.filter(x=>SprintRules.isDone(x.Status)).length;
  const rework=items.filter(x=>x.Retrabalho).length;
  const bugs=items.filter(x=>x.BugProducao).length;
  const valor=items.filter(x=>x.ValorAgregado).length;
  const open=items.filter(x=>SprintRules.isOpen(x.Status)).length;
  const withEst=items.filter(x=>x.EstH>0).length;
  const epicItems=items.filter(x=>x.Epico).length;
  const epicDone=items.filter(x=>x.Tipo==='Épico'&&SprintRules.isDone(x.Status)).length;
  let allocH=0;
  items.forEach(x=>{
    if(!x.RealH) return;
    const devs=devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p));
    if(devs.includes(dev)) allocH+=x.RealH/devs.length;
  });
  const ps=precStats(items);
  return{tot,done,rework,bugs,valor,open,withEst,epicItems,epicDone,allocH:f1(allocH),
    conclusao:pct(done,tot),reworkPct:pct(rework,tot),aderencia:pct(withEst,tot),
    netPrec:ps.avg,precLabel:ps.label};
}
function renderTimeOverview(rows){
  const stats=DEVS.filter(d=>rows.filter(x=>devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p)).includes(d)).length>0).map(d=>({d,...devStats(d,rows)}));
  const labels=stats.map(x=>x.d.split(' ')[0]);
  mk('tDevItems',{type:'bar',data:{labels,datasets:[
    {label:'Total',data:stats.map(x=>x.tot),backgroundColor:'rgba(29,110,245,.3)',borderRadius:3},
    {label:'Implementados',data:stats.map(x=>x.done),backgroundColor:'rgba(5,150,105,.7)',borderRadius:3},
  ]},options:{...bOpts(),plugins:{legend:{labels:{color:'#64748b',font:FONT,boxWidth:12}}}}});
  mk('tDevRework',{type:'bar',data:{labels,datasets:[
    {label:'Retrabalho (%)',data:stats.map(x=>x.reworkPct),backgroundColor:stats.map(x=>x.reworkPct>10?'rgba(220,38,38,.7)':'rgba(124,58,237,.6)'),borderRadius:3},
    {label:'Meta (10%)',data:stats.map(()=>10),type:'line',borderColor:'#d97706',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
  ]},options:{...bOpts('%')}});
  mk('tDevAdher',{type:'bar',data:{labels,datasets:[
    {label:'Cobertura de estimativa (%)',data:stats.map(x=>x.aderencia),backgroundColor:'rgba(13,148,136,.7)',borderRadius:3},
    {label:'Meta (90%)',data:stats.map(()=>90),type:'line',borderColor:'#dc2626',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
  ]},options:{...bOpts('%')}});
  const tipos=[...new Set(rows.map(x=>x.Tipo))].filter(Boolean);
  mk('tDevProfile',{type:'bar',data:{labels,datasets:tipos.map((t,i)=>({label:t,data:stats.map(st=>rows.filter(x=>devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p)).includes(st.d)&&x.Tipo===t).length),backgroundColor:PAL[i%PAL.length]+'99',borderRadius:2,stack:'s'}))},options:{...bOpts(),scales:{...bOpts().scales,x:{...bOpts().scales.x,stacked:true},y:{...bOpts().scales.y,stacked:true}},plugins:{legend:{labels:{color:'#64748b',font:FONT,boxWidth:12}}}}});
  const hDatasets=DEVS.filter(d=>stats.find(s=>s.d===d)).map((d,i)=>({label:d.split(' ')[0],data:SPRINTS.map(s=>devStats(d,DATA.filter(x=>x.Sprint===s)).allocH),backgroundColor:PAL[i%PAL.length]+'99',borderRadius:3}));
  mk('tDevHours',{type:'bar',data:{labels:SPRINTS.map(s=>`S${s}`),datasets:hDatasets},options:{...bOpts('h'),plugins:{legend:{labels:{color:'#64748b',font:FONT,boxWidth:12}}}}});
}
function renderTimeIndividual(dev,rows,spFilter){
  const st=devStats(dev,rows);
  const spRows=SPRINTS.map(s=>({s,...devStats(dev,DATA.filter(x=>x.Sprint===s))}));
  const totalItems=rows.length;
  const pctOfTeam=pct(st.tot,totalItems);
  // Capacidade da pessoa em cada sprint do filtro (a salva no Capacity, a herdada ou o padrão).
  const capOf=s=>SprintRules.capacityFor(undefined,s,dev).minutes/60;
  const cap=spFilter==='all'?SPRINTS.reduce((sum,s)=>sum+capOf(s),0):capOf(spFilter);
  const ocup=pct(st.allocH,cap);
  const gap=f1(cap-st.allocH);
  const initials=dev.split(' ').filter((_,i,a)=>i===0||i===a.length-1).map(x=>x[0]).join('');
  document.getElementById('dev-header').innerHTML=`<div class="dev-av">${esc(initials)}</div><div class="dev-info"><div class="dev-name">${esc(dev)}</div><div class="dev-meta">${spFilter==='all'?'Todas as sprints':`Sprint ${esc(spFilter)}`} · ${st.tot} itens</div></div>`;
  // individual KPIs
  const grid=document.getElementById('dev-kpis');grid.innerHTML='';
  const kpis=[
    {lbl:'Total de Itens',val:st.tot,sub:`${pctOfTeam}% do total do time`,cls:'blue'},
    {lbl:'Taxa de Conclusão',val:`${st.conclusao}%`,sub:`${st.done}/${st.tot} implementados`,cls:st.conclusao>=90?'green':'red'},
    {lbl:'Não Entregues',val:st.open,sub:`itens em aberto`,cls:st.open===0?'green':'yellow'},
    {lbl:'Épicos',val:st.epicItems,sub:`tasks de épico${st.epicDone?` · ${st.epicDone} concluído(s)`:''}`,cls:'neutral'},
    {lbl:'Bugs que Participou',val:st.bugs,sub:`itens com bug`,cls:st.bugs===0?'green':'red'},
    {lbl:'Retrabalho Gerado',val:`${st.reworkPct}%`,sub:`${st.rework} itens · meta <10%`,cls:st.reworkPct<=10?'green':'red'},
    {lbl:'Horas Registradas',val:`${st.allocH}h`,sub:`cap. ${cap}h`,cls:'neutral'},
    {lbl:'Taxa de Ocupação',val:`${ocup}%`,sub:`horas reais / capacidade`,cls:ocup>=70&&ocup<=110?'green':ocup<70?'yellow':'red'},
    {lbl:'Gap de Registro',val:`${gap}h`,sub:`capacidade − horas reais`,cls:gap<=10?'green':gap<=20?'yellow':'red'},
    {lbl:'Cobertura de Estimativa',val:`${st.aderencia}%`,sub:`${st.withEst}/${st.tot} · meta >90%`,cls:st.aderencia>=90?'green':'red'},
    {lbl:'Precisão da Estimativa',val:st.precLabel,sub:'desvio médio real vs estimado',cls:'neutral'},
  ];
  kpis.forEach(k=>{
    const div=document.createElement('div');div.className=`kpi ${k.cls}`;
    const fs=String(k.val).length>12?'font-size:14px':String(k.val).length>7?'font-size:18px':'';
    div.innerHTML=`<div class="kpi-accent"></div><div class="kpi-label">${k.lbl}</div><div class="kpi-val" style="${fs}">${k.val}</div><div class="kpi-sub">${k.sub}</div>`;
    grid.appendChild(div);
  });
  // Show/hide evolution charts
  const showCharts=spFilter==='all';
  document.getElementById('dev-charts-section').style.display=showCharts?'':'none';
  if(showCharts){
    const L=SPRINTS.map(s=>`S${s}`);
    mk('tDevConclusion',{type:'line',data:{labels:L,datasets:[
      {label:'Conclusão (%)',data:spRows.map(x=>x.conclusao),borderColor:'#1d6ef5',backgroundColor:'rgba(29,110,245,.07)',fill:true,tension:.4,pointBackgroundColor:'#1d6ef5',pointBorderColor:'#fff',pointRadius:5,pointBorderWidth:2},
      {label:'Meta (90%)',data:SPRINTS.map(()=>90),borderColor:'#dc2626',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
    ]},options:{...bOpts('%'),scales:{...bOpts('%').scales,y:{...bOpts('%').scales.y,min:0,max:100}}}});
    mk('tDevVolume',{type:'bar',data:{labels:L,datasets:[{label:'Itens',data:spRows.map(x=>x.tot),backgroundColor:'rgba(29,110,245,.5)',borderRadius:4}]},options:{...bOpts()}});
    mk('tDevHoursEvo',{type:'bar',data:{labels:L,datasets:[
      {label:'Horas registradas',data:spRows.map(x=>x.allocH),backgroundColor:'rgba(13,148,136,.6)',borderRadius:4},
      {label:'Capacidade da pessoa',data:SPRINTS.map(s=>capOf(s)),type:'line',borderColor:'#dc2626',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
    ]},options:{...bOpts('h')}});
    mk('tDevReworkEvo',{type:'bar',data:{labels:L,datasets:[
      {label:'Retrabalho (%)',data:spRows.map(x=>x.reworkPct),backgroundColor:spRows.map(x=>x.reworkPct>10?'rgba(220,38,38,.7)':'rgba(124,58,237,.6)'),borderRadius:4},
      {label:'Meta (10%)',data:SPRINTS.map(()=>10),type:'line',borderColor:'#d97706',borderDash:[5,4],borderWidth:1.5,pointRadius:0,fill:false},
    ]},options:{...bOpts('%')}});
    // Profile donuts
    const devItems=rows.filter(x=>devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p)).includes(dev));
    const tpMap={};devItems.forEach(x=>{tpMap[x.Tipo]=(tpMap[x.Tipo]||0)+1;});
    const tpE=Object.entries(tpMap);
    mk('tDevType',{type:'doughnut',data:{labels:tpE.map(x=>x[0]),datasets:[{data:tpE.map(x=>x[1]),backgroundColor:PAL,borderWidth:2,borderColor:'#fff'}]},options:donutOpts()});
    const planC=devItems.filter(x=>x.Planejada==='Planejada').length;
    const nplanC=devItems.filter(x=>x.Planejada==='Não Planejado').length;
    mk('tDevPlanned',{type:'doughnut',data:{labels:['Planejado','Não Planejado'],datasets:[{data:[planC,nplanC],backgroundColor:['#1d6ef5','#dc2626'],borderWidth:2,borderColor:'#fff'}]},options:donutOpts()});
    const prMap={};devItems.forEach(x=>{prMap[x.Prioridade]=(prMap[x.Prioridade]||0)+1;});
    const prOrd=['Crítica','Alta','Média','Baixa'];const prCol={'Crítica':'#dc2626','Alta':'#f97316','Média':'#1d6ef5','Baixa':'#94a3b8'};
    const prE=prOrd.filter(p=>prMap[p]).map(p=>[p,prMap[p]]);
    mk('tDevPriority',{type:'doughnut',data:{labels:prE.map(x=>x[0]),datasets:[{data:prE.map(x=>x[1]),backgroundColor:prE.map(x=>prCol[x[0]]),borderWidth:2,borderColor:'#fff'}]},options:donutOpts()});
  }
  // Dev table
  const devItems2=rows.filter(x=>devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p)).includes(dev));
  const dWrap=document.getElementById('dev-table-wrap');
  dWrap.innerHTML=`<div class="tbar"><span class="tbar-title">Itens</span><span class="tcnt">${devItems2.length}</span></div>
  <div class="tscroll"><table><thead><tr>
    <th>Item</th><th>Sprint</th><th>Status</th><th>Tipo</th><th>Épico</th><th>Est(h)</th><th>Real(h)</th><th>Retrab.</th><th>Bug Prod.</th><th>Melhorias</th>
  </tr></thead><tbody>${devItems2.map(x=>`<tr>
    <td title="${esc(x.Nome)}">${esc(x.Nome)}</td>
    <td class="cm">S${x.Sprint}</td>
    <td>${stBadge(x.Status)}</td>
    <td><span class="b bo">${esc(x.Tipo)}</span></td>
    <td>${epicBadge(x.Epico)}</td>
    <td class="cm">${x.EstH||'—'}</td>
    <td class="cm">${x.RealH||'—'}</td>
    <td>${boolBadge(x.Retrabalho)}</td>
    <td>${bugBadge(x.BugProducao)}</td>
    <td>${boolBadge(x.ValorAgregado,'★')}</td>
  </tr>`).join('')||'<tr><td colspan="10" class="nd">Nenhum item</td></tr>'}</tbody></table></div>`;
}

// ── RAW PAGE ──────────────────────────────────────────────────────────────────
// Abas da tela: Visão 360° (esteira das demandas, do Roadmap aos Implementados) e, na ordem do fluxo, Roadmap
// e Backlog (quadros do Monday configurados em Configurações), Sprint atual (todas as tarefas da sprint) e Suporte
// (Tipo = Suporte). Cada aba guarda os próprios filtros, sprint, ordenação e agrupamento; visualizações e filtros são
// os mesmos. Sem paginação: a lista mostra tudo.
const RAW_TABS=['visao360','roadmap','backlog','tarefas','suporte'];
const BOARD_TABS=['roadmap','backlog'];
/** Etapas da esteira da Visão 360°, na ordem do fluxo. */
const PIPELINE_STAGES=[
  {key:'roadmap',label:'Roadmap',color:'#7c3aed'},
  {key:'priorizado',label:'Priorizado',color:'#52638e'},
  {key:'andamento',label:'Em andamento',color:'#fa6423'},
  {key:'qualidade',label:'Em qualidade',color:'#2563eb'},
  {key:'suporte',label:'Suporte',color:'#0891b2'},
  {key:'implementado',label:'Implementados',color:'#06a340'},
];
/** Opção do filtro de clientes para itens com a coluna Cliente vazia. */
const RAW_NO_CLIENT='__sem_cliente__';
const CAN_UPDATE_ITEMS=@json(auth()->user()->can('update-items'));
// A mesma lista filtrada em tabela, quadro Kanban ou lista agrupada; a escolha fica guardada no navegador.
const RAW_VIEWS=['table','board','list'];
const rawPref=key=>{try{return localStorage.getItem('yuv.tarefas.'+key);}catch{return null;}};
const rawSavePref=(key,value)=>{try{localStorage.setItem('yuv.tarefas.'+key,value);}catch{}};
const isSupportTask=x=>SprintRules.normalize(x.Tipo)==='suporte';
const isBoardTab=(tab=rawTab)=>!RAW_IS_BOARD&&BOARD_TABS.includes(tab);
const isOverviewTab=(tab=rawTab)=>!RAW_IS_BOARD&&tab==='visao360';
let rawView=RAW_VIEWS.includes(rawPref('view'))?rawPref('view'):'table';
let rawTab=RAW_TABS.includes(rawPref('tab'))?rawPref('tab'):'tarefas';
const rawTabState={};
function rawState(tab=rawTab){
  return rawTabState[tab]||=({sprint:null,devs:new Set(),statuses:new Set(),clients:new Set(),impacts:new Set(),origins:new Set(),modules:new Set(),efforts:new Set(),
    flags:new Set(),tipo:'all',q:'',sort:isBoardTab(tab)?{col:'Nome',asc:true}:{col:'Sprint',asc:true},group:rawPref('group.'+tab)||'status'});
}
/** Ordem de fluxo dos status de cada quadro (o Monday guarda os status em outra ordem); status desconhecidos vão para o fim. */
const BOARD_FUNNELS={
  roadmap:['novo','necessita informacoes','mockup pendente','aguardando validacao','dependencia externa','validado','descontinuado'],
  backlog:['falta escopo','refinamento tecnico','mockup','preparado','adicionado ao backlog'],
};
const BOARD_TITLES={roadmap:'Roadmap',backlog:'Backlog'};
/** Dados de cada aba de quadro, lidos de /api/board-tabs/{aba}. */
const RAW_BOARDS=Object.fromEntries(BOARD_TABS.map(tab=>[tab,{loaded:false,loading:false,configured:true,rows:[],statusOptions:[],fields:[],titles:{},boardName:'',error:''}]));
window.RAW_BOARDS=RAW_BOARDS;
function boardStatuses(tab=rawTab){
  const funnel=BOARD_FUNNELS[tab]||[];
  const rank=label=>{const i=funnel.indexOf(SprintRules.normalize(label));return i<0?funnel.length:i;};
  return [...RAW_BOARDS[tab].statusOptions].sort((a,b)=>rank(a.label)-rank(b.label));
}
/** Lê o quadro da aba; o servidor reaproveita o cache dentro do intervalo de atualização. */
async function loadBoardTab(tab,force=false){
  const board=RAW_BOARDS[tab];
  if(!board||board.loading) return;
  board.loading=true;
  try{
    const result=await mondayRequest(`/api/board-tabs/${tab}${force?'?force=1':''}`);
    Object.assign(board,{configured:result.configured,rows:result.rows||[],statusOptions:result.statusOptions||[],priorityOptions:result.priorityOptions||[],fields:result.fields||[],titles:result.titles||{},boardName:result.boardName||'',error:''});
    // Quadro vencido: a tela já mostra o que estava salvo e o servidor busca o novo; ele chega na consulta seguinte.
    board.followUps=result.refreshing?(board.followUps||0)+1:0;
    if(result.refreshing&&board.followUps<=4) setTimeout(()=>loadBoardTab(tab),15000);
  }catch(error){board.error=error.message;}
  finally{board.loading=false;board.loaded=true;}
  if(currentPage==='raw'){if(rawTab===tab||isOverviewTab()) buildRawFilters();renderRaw();}
}
/** Status do Funil de Demandas de quem já seguiu para o backlog (o antigo "Adicionado ao Backlog" virou "Validado" e "Adicionado no backlog"). */
const ROADMAP_FORWARDED=['validado','adicionado no backlog','adicionado ao backlog'];
/** A mesma demanda em quadros diferentes: os cards não têm vínculo preenchido no Monday, então valem os nomes iguais (sem o "(copy)"). */
const demandKey=x=>SprintRules.normalize(clean(x.Nome).replace(/\s*\(copy\)\s*/gi,' '));
/**
 * Etapa de uma tarefa: concluído só em Implementados; Tipo Suporte ainda não implementado em Suporte; status de QA em
 * qualidade; o resto (inclusive Aguardando Deploy) em andamento.
 */
const taskStage=x=>SprintRules.isDone(x.Status)?'implementado':isSupportTask(x)?'suporte':SprintRules.isInTest(x.Status)?'qualidade':'andamento';
/**
 * Demandas da esteira da Visão 360°, cada uma numa etapa só, a mais avançada:
 * - Roadmap: cards do Funil de Demandas; Priorizado: cards do Product Backlog (Implementado no quadro vai para Implementados);
 * - tarefas da sprint ativa: Em andamento, Em qualidade, Suporte ou Implementados, pelo status e pelo tipo;
 * - tarefas implementadas de qualquer sprint entram em Implementados;
 * - tarefa aberta de outra sprint só entra quando é a mesma demanda de um card do Roadmap ou do Backlog, e então substitui o card do quadro.
 * Retirados (Descontinuado, Despriorizado, Cancelado) ficam de fora, assim como os cards do Roadmap já "Validado" ou "Adicionado no backlog":
 * eles seguem nas etapas seguintes pelo card do Backlog ou da tarefa. Cópias recalculadas a cada renderização.
 */
function overviewRows(){
  const active=defaultSprint(),stageRank=key=>PIPELINE_STAGES.findIndex(stage=>stage.key===key);
  const demands=new Map();
  BOARD_TABS.forEach(tab=>RAW_BOARDS[tab].rows.filter(x=>!SprintRules.isRemoved(x.Status)).forEach(x=>{
    const row={...x,Etapa:SprintRules.isDone(x.Status)?'implementado':tab==='roadmap'?'roadmap':'priorizado',Quadro:tab};
    const current=demands.get(demandKey(x));
    if(!current||stageRank(row.Etapa)>stageRank(current.Etapa)) demands.set(demandKey(x),row);
  }));
  // A linha da sprint mais recente é onde a tarefa está (cards arrastados aparecem em várias sprints), com o status de
  // hoje: as sprints encerradas chegam congeladas no último dia, e o card pode ter sido implementado depois.
  const tasks=new Map(),liveStatus=window.MONDAY_LIVE_STATUS||{};
  DATA.filter(x=>x.Sprint).forEach(x=>{const current=tasks.get(demandKey(x));if(!current||x.Sprint>current.Sprint) tasks.set(demandKey(x),{...x,Status:liveStatus[x.Id]??x.Status});});
  tasks.forEach((x,key)=>{
    if(SprintRules.isRemoved(x.Status)||(x.Sprint!==active&&!demands.has(key)&&!SprintRules.isDone(x.Status))) return;
    const stage=active!==null&&x.Sprint>active&&!SprintRules.isDone(x.Status)?'priorizado':taskStage(x);
    demands.set(key,{...x,Etapa:stage,Quadro:'tarefas'});
  });
  // Os cards que já seguiram para o backlog ainda servem para ligar a demanda à tarefa acima, mas não ficam na coluna Roadmap.
  return [...demands.values()].filter(x=>!(x.Etapa==='roadmap'&&ROADMAP_FORWARDED.includes(SprintRules.normalize(x.Status))));
}
/** Esteira do cliente selecionado na Visão 360°, com os filtros aplicados: o que o botão Exportar imagem baixa. */
let rawExport=null;
async function exportClientPipeline(){
  if(!rawExport) return;
  const button=document.getElementById('raw-export');
  button.disabled=true;button.textContent='Gerando imagem...';
  try{await PipelineExport.download({...rawExport,stages:PIPELINE_STAGES,syncedAt:window.MONDAY_LAST_SYNC});}
  catch(error){TaskViews.toast(`Não foi possível gerar a imagem: ${error.message}`,'error');}
  finally{button.disabled=false;button.textContent='⤓ Exportar imagem';}
}
/** Cor do status de uma demanda da esteira: a do quadro de onde ela vem. */
const overviewStatusColor=x=>(x.Quadro==='tarefas'?window.MONDAY_STATUS_OPTIONS||[]:RAW_BOARDS[x.Quadro].statusOptions).find(o=>o.label===x.Status)?.color||'#94a3b8';
const rawLink=x=>x.Id?`<button type="button" class="raw-link" onclick="ItemDetail.open('${esc(x.Id)}')">${esc(x.Nome)}</button>`:esc(x.Nome);
const boardStatusChip=(tab,label)=>label?`<span class="tv-status" style="--st:${esc(RAW_BOARDS[tab].statusOptions.find(o=>o.label===label)?.color||'#94a3b8')}">${esc(label)}</span>`:'—';
/** Rótulo de um campo nas abas de quadro: o título real da coluna no Monday (ex.: Impacto, Severidade). */
const boardLabel=(field,fallback,tab=rawTab)=>RAW_BOARDS[tab]?.titles?.[field]||fallback;
const TASK_COLUMNS=[
  {key:'Nome',label:'Item',title:true,cell:rawLink},
  {key:'Responsavel',label:'Responsável',cls:'cm',cell:x=>esc(devPeople(x).filter(p=>!SprintRules.isExcludedPerson(p))[0]?.split(' ')[0]||'—')},
  {key:'Cliente',label:'Cliente',cell:x=>esc(x.Cliente)||'—'},
  {key:'Sprint',label:'Sprint',cls:'cm',cell:x=>`Sprint ${x.Sprint}`},
  {key:'Status',label:'Status',cell:x=>stBadge(x.Status)},
  {key:'Prioridade',label:'Prioridade',cell:x=>prioBadge(x.Prioridade)},
  {key:'Tipo',label:'Tipo',cell:x=>`<span class="b bo">${esc(x.Tipo)}</span>`},
  {key:'Epico',label:'Épico',cell:x=>epicBadge(x.Epico)},
  {key:'EstH',label:'Est(h)',cls:'cm',cell:x=>x.EstH||'—'},
  {key:'RealH',label:'Real(h)',cls:'cm',cell:x=>x.RealH||'—'},
  {key:'Planejada',label:'Planejado',cell:x=>x.Planejada==='Planejada'?'<span class="b bval">Sim</span>':x.Planejada==='Não Planejado'?'<span class="b bs">Não</span>':'—'},
  {key:'Retrabalho',label:'Retrab.',cell:x=>boolBadge(x.Retrabalho)},
  {key:'BugProducao',label:'Bug Prod.',cell:x=>bugBadge(x.BugProducao)},
  {key:'ValorAgregado',label:'Melhorias',cell:x=>boolBadge(x.ValorAgregado,'★')},
];
/** Colunas das abas de quadro: só as que o quadro tem, com o título real de cada uma. */
function boardColumns(tab=rawTab){
  const has=field=>RAW_BOARDS[tab].fields.includes(field);
  return [
    {key:'Nome',label:'Item',title:true,cell:rawLink},
    {key:'Status',label:boardLabel('Status','Status',tab),cell:x=>boardStatusChip(tab,x.Status)},
    has('Prioridade')&&{key:'Prioridade',label:boardLabel('Prioridade','Prioridade',tab),cell:x=>x.Prioridade?prioBadge(x.Prioridade):'—'},
    has('Tipo')&&{key:'Tipo',label:boardLabel('Tipo','Tipo',tab),cell:x=>x.Tipo?`<span class="b bo">${esc(x.Tipo)}</span>`:'—'},
    has('Responsavel')&&{key:'Responsavel',label:boardLabel('Responsavel','Responsável',tab),cell:x=>esc(x.Responsavel)||'—'},
    has('Origem')&&{key:'Origem',label:boardLabel('Origem','Origem',tab),cell:x=>esc(x.Origem)||'—'},
    has('Modulo')&&{key:'Modulo',label:boardLabel('Modulo','Módulo',tab),cell:x=>esc(x.Modulo)||'—'},
    has('Esforco')&&{key:'Esforco',label:boardLabel('Esforco','Esforço',tab),cell:x=>esc(x.Esforco)||'—'},
    has('Cliente')&&{key:'Cliente',label:boardLabel('Cliente','Cliente',tab),cell:x=>esc(x.Cliente)||'—'},
    has('Solicitante')&&{key:'Solicitante',label:boardLabel('Solicitante','Solicitante',tab),cell:x=>esc(x.Solicitante)||'—'},
    has('EstH')&&{key:'EstH',label:'Est(h)',cls:'cm',cell:x=>x.EstH??'—'},
    has('DataRegistro')&&{key:'DataRegistro',label:boardLabel('DataRegistro','Registro',tab),cls:'cm',cell:x=>esc(x.DataRegistro)||'—'},
  ].filter(Boolean);
}
/** Agrupamentos do Kanban e da lista: por etapa nas tarefas; pelo fluxo de status e pelos campos do quadro nas abas de quadro. */
function rawGroups(tab=rawTab){
  if(!isBoardTab(tab)) return [['status','Etapa (Backlog → Concluído)'],['responsavel','Responsável'],['cliente','Cliente'],['prioridade','Prioridade'],['tipo','Tipo'],['epico','Épico'],['sprint','Sprint']];
  const has=field=>RAW_BOARDS[tab].fields.includes(field);
  return [['status','Status (fluxo)',true],['prioridade',boardLabel('Prioridade','Prioridade',tab),has('Prioridade')],['tipo','Tipo',has('Tipo')],
    ['responsavel',boardLabel('Responsavel','Responsável',tab),has('Responsavel')],['origem','Origem',has('Origem')],['modulo','Módulo',has('Modulo')],
    ['esforco','Esforço',has('Esforco')],['cliente','Cliente',has('Cliente')]].filter(group=>group[2]).map(([value,label])=>[value,label]);
}
function rawDataset(tab=rawTab){
  if(isOverviewTab(tab)) return overviewRows();
  if(isBoardTab(tab)) return RAW_BOARDS[tab].rows;
  const rows=DATA.filter(x=>x.Sprint);
  return tab==='suporte'?rows.filter(isSupportTask):rows;
}
function chooseRawTab(tab){rawTab=tab;rawSavePref('tab',tab);buildRawFilters();renderRaw();}
function chooseRawView(view){rawView=view;rawSavePref('view',view);renderRaw();}
function chooseRawGroup(group){rawState().group=group;rawSavePref('group.'+rawTab,group);renderRaw();}
function chooseRawSprint(value){
  rawState().sprint=value;
  currentSprint=value==='all'?null:Number(value);
  if(currentPage==='raw') history.replaceState({page:'raw',sp:currentSprint},'',screenUrl('raw',currentSprint));
  renderRaw();
}
/** Opções dos filtros a partir dos itens da aba atual, mantendo o que já estava marcado nela. */
function buildRawFilters(){
  if(RAW_IS_BOARD) return;
  const s=rawState(),rows=rawDataset(),board=isBoardTab(),overview=isOverviewTab();
  const has=field=>!board||RAW_BOARDS[rawTab].fields.includes(field);
  const uniq=field=>[...new Set(rows.map(x=>clean(x[field])).filter(Boolean))].sort((a,b)=>a.localeCompare(b));
  const opts=values=>values.map(v=>({value:v,label:v}));
  const people=[...new Set(rows.flatMap(x=>devPeople(x)))].sort((a,b)=>a.localeCompare(b));
  document.getElementById('rawDevMs').hidden=!people.length;
  renderMultiSelect('rawDevMs',{label:'Responsáveis',all:'Todos os responsáveis',search:true,selected:s.devs,options:opts(people)});
  const statuses=board?boardStatuses().map(o=>o.label).filter(l=>rows.some(x=>x.Status===l)):uniq('Status');
  renderMultiSelect('rawStatusMs',{label:'Status',all:'Todos os status',selected:s.statuses,options:opts(statuses)});
  document.getElementById('rawClientMs').hidden=!has('Cliente');
  renderMultiSelect('rawClientMs',{label:'Clientes',all:'Todos os clientes',search:true,selected:s.clients,options:[...opts(uniq('Cliente')),{value:RAW_NO_CLIENT,label:'Sem cliente'}]});
  for(const [id,field,label,set] of [['rawImpactMs','Prioridade',boardLabel('Prioridade','Prioridade'),s.impacts],['rawOriginMs','Origem','Origem',s.origins],
    ['rawModuleMs','Modulo','Módulo',s.modules],['rawEffortMs','Esforco','Esforço',s.efforts]]){
    const show=board?has(field):overview&&field==='Prioridade';
    document.getElementById(id).hidden=!show;
    if(show) renderMultiSelect(id,{label,all:`${label}: todos`,selected:set,options:opts(uniq(field))});
  }
  const tipoSel=document.getElementById('rawTipoSel');
  tipoSel.length=1;
  uniq('Tipo').forEach(t=>tipoSel.appendChild(new Option(t,t)));
  if(![...tipoSel.options].some(o=>o.value===s.tipo)) s.tipo='all';
  tipoSel.value=s.tipo;
  tipoSel.hidden=rawTab==='suporte'||!has('Tipo');
  document.getElementById('rawSearch').value=s.q;
  document.getElementById('raw-filters').hidden=board||overview;
  document.querySelectorAll('#raw-filters .tfbtn').forEach(b=>b.classList.toggle('active',s.flags.has(b.id.slice(2))));
  const groupSel=document.getElementById('rawGroupSel'),groups=rawGroups();
  groupSel.replaceChildren(...groups.map(([value,label])=>new Option(label,value)));
  if(!groups.some(([value])=>value===s.group)) s.group='status';
  groupSel.value=s.group;
}
function clearRawFilters(){
  const s=rawState();
  [s.devs,s.statuses,s.clients,s.impacts,s.origins,s.modules,s.efforts,s.flags].forEach(set=>set.clear());
  s.tipo='all'; s.q='';
  buildRawFilters(); renderRaw();
}
function toggleRawFilter(f){
  const flags=rawState().flags;
  if(flags.has(f)) flags.delete(f); else flags.add(f);
  document.getElementById('rf'+f)?.classList.toggle('active',flags.has(f));
  renderRaw();
}
function sortRaw(col){const s=rawState();s.sort=s.sort.col===col?{col,asc:!s.sort.asc}:{col,asc:true};renderRaw();}
function showBoardMessage(title,message){
  document.getElementById('raw-list-card').hidden=true;
  document.getElementById('raw-roadmap').hidden=false;
  document.getElementById('raw-roadmap-title').textContent=title;
  document.getElementById('raw-roadmap-msg').innerHTML=message;
}
/**
 * Alteração em massa (tabela e lista): campos que o quadro da aba tem e as opções de cada um. Status e Prioridade
 * usam os rótulos do Monday (sem eles, os valores presentes na aba); Cliente aceita texto livre com sugestões.
 */
function rawBulkContext(board,boardData){
  const has=field=>!board||boardData.fields.includes(field);
  const present=field=>[...new Set(rawDataset().map(x=>clean(x[field])).filter(Boolean))].sort((a,b)=>a.localeCompare(b));
  const labels=(options,field)=>options?.length?options.map(o=>o.label):present(field);
  return {
    key:rawTab,
    // Na Visão 360° os cards vêm de quadros com status diferentes: a alteração é feita na aba de cada quadro.
    enabled:CAN_UPDATE_ITEMS&&rawView!=='board'&&!isOverviewTab(),
    fields:[['Status','Status'],['Prioridade','Prioridade'],['Cliente','Cliente']].filter(([key])=>key==='Status'||has(key)).map(([key,label])=>({key,label:board?boardLabel(key,label):label})),
    options:{
      Status:board?boardStatuses().map(o=>o.label):labels(window.MONDAY_STATUS_OPTIONS,'Status'),
      Prioridade:labels(board?boardData.priorityOptions:window.MONDAY_PRIORITY_OPTIONS,'Prioridade'),
      Cliente:present('Cliente'),
    },
    source:board?boardData.rows:DATA,
    onChange:()=>{buildRawFilters();renderRaw();},
  };
}
function renderRaw(){
  if(RAW_IS_BOARD) return;
  document.querySelectorAll('#raw-tabs [data-tab]').forEach(b=>b.setAttribute('aria-selected',String(b.dataset.tab===rawTab)));
  const spSel=document.getElementById('rawSpSel');
  const active=defaultSprint();
  [...spSel.options].forEach(o=>{if(o.value!=='all') o.textContent=`Sprint ${o.value}${Number(o.value)===active?' (ativa)':''}`;});
  const sprintOf=tab=>{const wanted=rawState(tab).sprint??(active===null?'all':String(active));return [...spSel.options].some(o=>o.value===wanted)?wanted:'all';};
  const inSprint=(tab,rows)=>{const v=sprintOf(tab);return rows.filter(x=>v==='all'||x.Sprint===parseInt(v));};
  document.getElementById('raw-tab-count-tarefas').textContent=inSprint('tarefas',rawDataset('tarefas')).length;
  document.getElementById('raw-tab-count-suporte').textContent=inSprint('suporte',rawDataset('suporte')).length;
  BOARD_TABS.forEach(tab=>{const b=RAW_BOARDS[tab];document.getElementById(`raw-tab-count-${tab}`).textContent=b.loaded&&b.configured&&!b.error?b.rows.length:'';});
  const boardsLoaded=BOARD_TABS.every(tab=>RAW_BOARDS[tab].loaded);
  document.getElementById('raw-tab-count-visao360').textContent=boardsLoaded?rawDataset('visao360').length:'';
  const board=isBoardTab(),overview=isOverviewTab(),boardData=RAW_BOARDS[rawTab];
  if(overview&&!boardsLoaded){
    showBoardMessage('Visão 360°','Carregando os itens do Roadmap e do Backlog...');
    BOARD_TABS.forEach(tab=>loadBoardTab(tab));
    return;
  }
  if(board&&!boardData.loaded){
    showBoardMessage(BOARD_TITLES[rawTab],`Carregando os itens do ${dataSourceName()}...`);
    loadBoardTab(rawTab);
    return;
  }
  if(board&&!boardData.configured){
    showBoardMessage(`${BOARD_TITLES[rawTab]} não configurado`,`Informe o quadro da aba em <b>Configurações → Abas Roadmap e Backlog</b>.${canAccessScreen('settings')?' <a href="#" onclick="navigate(\'settings\');return false">Abrir Configurações</a>':' Peça a quem administra as configurações.'}`);
    return;
  }
  if(board&&boardData.error){
    showBoardMessage(`Não foi possível carregar o ${BOARD_TITLES[rawTab]}`,`${esc(boardData.error)} <a href="#" onclick="loadBoardTab(rawTab,true);return false">Tentar de novo</a>`);
    return;
  }
  document.getElementById('raw-list-card').hidden=false;
  document.getElementById('raw-roadmap').hidden=true;
  const s=rawState();
  const support=rawTab==='suporte';
  document.getElementById('raw-title').textContent=overview?'Visão 360°':board?(boardData.boardName||BOARD_TITLES[rawTab]):support?'Suporte da sprint':'Sprint atual';
  spSel.hidden=board||overview;
  const sp=board||overview?'all':(spSel.value=sprintOf(rawTab));
  const tipo=support?'all':s.tipo;
  const q=s.q.toLowerCase();
  let rows=board||overview?rawDataset():inSprint(rawTab,rawDataset());
  if(s.devs.size) rows=rows.filter(x=>devPeople(x).some(p=>s.devs.has(p)));
  if(s.statuses.size) rows=rows.filter(x=>s.statuses.has(x.Status));
  if(s.clients.size) rows=rows.filter(x=>s.clients.has(clean(x.Cliente)||RAW_NO_CLIENT));
  if(s.impacts.size) rows=rows.filter(x=>s.impacts.has(clean(x.Prioridade)));
  if(s.origins.size) rows=rows.filter(x=>s.origins.has(clean(x.Origem)));
  if(s.modules.size) rows=rows.filter(x=>s.modules.has(clean(x.Modulo)));
  if(s.efforts.size) rows=rows.filter(x=>s.efforts.has(clean(x.Esforco)));
  if(tipo!=='all') rows=rows.filter(x=>x.Tipo===tipo);
  if(s.flags.has('bug')) rows=rows.filter(x=>x.BugProducao);
  if(s.flags.has('val')) rows=rows.filter(x=>x.ValorAgregado);
  if(s.flags.has('rework')) rows=rows.filter(x=>x.Retrabalho);
  if(s.flags.has('epic')) rows=rows.filter(x=>x.Epico);
  if(q) rows=rows.filter(x=>[x.Nome,x.Responsavel,x.Status,x.Cliente,x.Solicitante].some(v=>clean(v).toLowerCase().includes(q)));
  document.getElementById('rawClear').hidden=![s.devs,s.statuses,s.clients,s.impacts,s.origins,s.modules,s.efforts,s.flags].some(set=>set.size)&&tipo==='all'&&!q;
  rows=[...rows].sort((a,b)=>{
    const av=a[s.sort.col]??'',bv=b[s.sort.col]??'';
    if(typeof av==='number'||typeof bv==='number') return s.sort.asc?(Number(av)||0)-(Number(bv)||0):(Number(bv)||0)-(Number(av)||0);
    return s.sort.asc?String(av).localeCompare(String(bv)):String(bv).localeCompare(String(av));
  });
  const count=`${rows.length} ${rows.length===1?'item':'itens'}`;
  // Quadro sem configuração ou com erro fica fora da Visão 360°; o aviso evita achar que o card não existe.
  const missing=overview?BOARD_TABS.filter(tab=>!RAW_BOARDS[tab].configured||RAW_BOARDS[tab].error).map(tab=>BOARD_TITLES[tab]):[];
  document.getElementById('raw-cnt').textContent=missing.length?`${count} · sem ${missing.join(' e ')}`:count;
  // A Visão 360° é sempre a esteira: sem troca de visualização nem agrupamento.
  document.querySelector('.raw-viewbar').style.display=overview?'none':'';
  // Exportar imagem: só com um cliente no filtro, para o CS enviar a esteira daquele cliente.
  const exportClient=overview&&s.clients.size===1&&!s.clients.has(RAW_NO_CLIENT)?[...s.clients][0]:null;
  document.getElementById('raw-export').hidden=!exportClient;
  rawExport=exportClient?{client:exportClient,rows}:null;
  if(overview){
    // Com um cliente só no filtro, a esteira vira o quadro de demandas daquele cliente.
    if(exportClient) document.getElementById('raw-title').textContent=`Demandas ${exportClient}`;
    document.getElementById('raw-table-view').hidden=true;
    document.getElementById('raw-board-view').hidden=false;
    BulkEdit.update(rawBulkContext(board,boardData),rows);
    TaskViews.renderPipeline(document.getElementById('raw-board-view'),rows,{stages:PIPELINE_STAGES,statusColor:overviewStatusColor});
    return;
  }
  document.querySelectorAll('#raw-views [data-view]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.view===rawView)));
  document.getElementById('rawGroupSel').closest('label').hidden=rawView==='table';
  document.getElementById('raw-table-view').hidden=rawView!=='table';
  document.getElementById('raw-board-view').hidden=rawView==='table';
  BulkEdit.update(rawBulkContext(board,boardData),rows);
  if(rawView!=='table'){
    TaskViews.render(document.getElementById('raw-board-view'),rows,{view:rawView,groupBy:s.group,showSprint:!board&&sp==='all',canMove:CAN_UPDATE_ITEMS,
      mode:board?'board':'tasks',statusOptions:board?boardStatuses():null,source:board?boardData.rows:DATA});
    return;
  }
  const columns=board?boardColumns():TASK_COLUMNS;
  const bulk=BulkEdit.enabled();
  document.getElementById('raw-head').innerHTML=`<tr>${bulk?'<th class="bulk-cell"></th>':''}${columns.map(c=>`<th onclick="sortRaw('${c.key}')">${esc(c.label)}${s.sort.col===c.key?(s.sort.asc?' ▲':' ▼'):''}</th>`).join('')}</tr>`;
  document.getElementById('raw-body').innerHTML=rows.map(x=>`<tr>${bulk?`<td class="bulk-cell">${BulkEdit.checkbox(x)}</td>`:''}${columns.map(c=>`<td${c.cls?` class="${c.cls}"`:''}${c.title?` title="${esc(x.Nome)}"`:''}>${c.cell(x)}</td>`).join('')}</tr>`).join('')
    ||`<tr><td colspan="${columns.length+(bulk?1:0)}" class="nd">Nenhum item com esses filtros.</td></tr>`;
  document.getElementById('raw-pgr').textContent=count;
}

// ── INIT ──────────────────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded',()=>{
  initSprintNav();
  const {page,sprint}=screenFromUrl();
  navigate(page||'control-tower',sprint,{history:'replace'});
});
window.addEventListener('popstate',()=>{
  const {page,sprint}=screenFromUrl();
  navigate(page||'control-tower',sprint,{history:'none'});
});
</script>
<!-- Fora das telas: os indicadores do Dashboard e da tela Sprints e o detalhe do card abrem de qualquer tela. -->
<div class="kpi-tip" id="kpi-tip" role="tooltip" hidden></div>
<dialog class="kpi-modal" id="kpi-modal" aria-label="Tasks do indicador" onclick="if(event.target===this) this.close()"></dialog>
<dialog class="kpi-modal task-modal" id="item-modal" aria-label="Detalhe do card"></dialog>
<script src="{{ URL::versioned('monday-client.js') }}"></script>
<script src="{{ URL::versioned('settings-source.js') }}"></script>
<script src="{{ URL::versioned('final-sync.js') }}"></script>
<script src="{{ URL::versioned('board-columns-admin.js') }}"></script>
<script src="{{ URL::versioned('board-field-mappings.js') }}"></script>
<script src="{{ URL::versioned('bombeiro.js') }}"></script>
<script src="{{ URL::versioned('sprint-panel.js') }}"></script>
<script src="{{ URL::versioned('panel-carousel.js') }}"></script>
<script src="{{ URL::versioned('capacity.js') }}"></script>
<script src="{{ URL::versioned('hours-strip.js') }}"></script>
<script src="{{ URL::versioned('forecast.js') }}"></script>
<script src="{{ URL::versioned('consumption.js') }}"></script>
<script src="{{ URL::versioned('release.js') }}"></script>
<script src="{{ URL::versioned('control-tower.js') }}"></script>
<script src="{{ URL::versioned('burndown.js') }}"></script>
<script src="{{ URL::versioned('ceremony.js') }}"></script>
<script src="{{ URL::versioned('ceremony-minutes.js') }}"></script>
<script src="{{ URL::versioned('planning.js') }}"></script>
<script src="{{ URL::versioned('daily.js') }}"></script>
<script src="{{ URL::versioned('retro.js') }}"></script>
<script src="{{ URL::versioned('review.js') }}"></script>
<script src="{{ URL::versioned('okrs.js') }}"></script>
<script src="{{ URL::versioned('scrum-indicators.js') }}"></script>
<script src="{{ URL::versioned('users.js') }}"></script>
<script src="{{ URL::versioned('attachments.js') }}"></script>
<script src="{{ URL::versioned('board-columns.js') }}"></script>
<script src="{{ URL::versioned('board-cells.js') }}"></script>
<script src="{{ URL::versioned('item-detail.js') }}"></script>
<script src="{{ URL::versioned('move-board.js') }}"></script>
<script src="{{ URL::versioned('bulk-edit.js') }}"></script>
<script src="{{ URL::versioned('task-views.js') }}"></script>
<script src="{{ URL::versioned('kanban.js') }}"></script>
<script src="{{ URL::versioned('sprint-list.js') }}"></script>
<script src="{{ URL::versioned('board-automations.js') }}"></script>
<script src="{{ URL::versioned('pipeline-export.js') }}"></script>
<script src="https://cdn.jsdelivr.net/npm/driver.js@1.3.1/dist/driver.js.iife.js"></script>
<script src="{{ URL::versioned('screen-tours.js') }}"></script>
<script src="{{ URL::versioned('tour.js') }}"></script>
@can('create-tickets')
<button type="button" id="nt-fab" class="nt-fab" aria-label="Nova solicitação" aria-expanded="false" title="Nova solicitação" data-user="{{ auth()->user()->name }}" onclick="NewTicket.toggleChat()">
  <svg class="nt-fab-chat" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v8a2.5 2.5 0 0 1-2.5 2.5H10l-4.2 3.6c-.5.4-1.3.1-1.3-.6V16A2.5 2.5 0 0 1 4 13.5z"/><path d="M12 6.5v6M9 9.5h6" class="nt-fab-plus"/></svg>
  <span class="nt-fab-close" aria-hidden="true">✕</span>
</button>
<script src="{{ URL::versioned('new-ticket.js') }}"></script>
@endcan
</body></html>

