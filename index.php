<?php
// index.php
// Single-file AI assistant app (frontend + backend).
// DB credentials provided by user:
$DB_HOST = '127.0.0.1';
$DB_USER = 'ui2l7qdzubiqm';
$DB_PASS = 'da0yqxeahvvr';
$DB_NAME = 'dbme7m3pw7mfgf';
$DB_PORT = 3306;

// Configuration: choose a model and set HF_API_KEY (Hugging Face Inference API).
// You can replace provider logic in call_ai() to use other free APIs.
$CONFIG = [
    'hf_model' => 'gpt2', // default model; change to a more capable model if you have access.
    // Option 1: set here (NOT recommended for production):
    // 'HF_API_KEY' => 'hf_xxx',
    // Option 2 (recommended): set environment variable HF_API_KEY on server.
    'HF_API_KEY' => getenv('HF_API_KEY') ?: null,
    'max_tokens' => 256,
];

// --- Initialize DB (create tables if needed) ---
$mysqli = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME, $DB_PORT);
if ($mysqli->connect_errno) {
    http_response_code(500);
    echo "Database connection failed: " . htmlspecialchars($mysqli->connect_error);
    exit;
}
$mysqli->set_charset('utf8mb4');

// Create tables if they don't exist (history + saved responses)
$mysqli->query("
CREATE TABLE IF NOT EXISTS chat_history (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_message TEXT,
  assistant_message TEXT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
");

$mysqli->query("
CREATE TABLE IF NOT EXISTS saved_responses (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(255),
  content TEXT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
");

// --- Helpers ---
function json_exit($data) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function clean_text($s) {
    return trim($s);
}

// Call AI provider (Hugging Face Inference API by default).
function call_ai($prompt, $CONFIG) {
    $prompt = (string)$prompt;
    // If no API key provided, return a simple local echo/fallback assistant
    if (empty($CONFIG['HF_API_KEY'])) {
        // Generate a basic heuristic reply as fallback
        $reply = "Assistant (local fallback): I don't have an API key configured. Here's a brief synthesis of your request:\n\n";
        $reply .= substr("You asked: " . $prompt . "\n\nSuggestions:\n- Try being specific about output format.\n- Use a template from the sidebar for common tasks.\n", 0, 800);
        return $reply;
    }

    // Build request to Hugging Face Inference API
    $model = $CONFIG['hf_model'];
    $apiUrl = "https://api-inference.huggingface.co/models/" . rawurlencode($model);
    $payload = [
        "inputs" => $prompt,
        "parameters" => [
            "max_new_tokens" => (int)$CONFIG['max_tokens'],
            "temperature" => 0.7,
            "top_p" => 0.9
        ],
        "options" => ["wait_for_model" => true]
    ];
    $ch = curl_init($apiUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $headers = [
        'Authorization: Bearer ' . $CONFIG['HF_API_KEY'],
        'Content-Type: application/json'
    ];
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err || $status >= 400 || !$resp) {
        $errMsg = $err ? $err : "HTTP status $status";
        return "AI provider error: $errMsg. (Check API key, model name, or provider availability.)";
    }

    // HF returns different shapes for different models — try to decode intelligently
    $decoded = json_decode($resp, true);
    if ($decoded === null) {
        // Not JSON? Some models return plain text
        return $resp;
    }

    // Typical shaped: [{ "generated_text": "..." }]
    if (is_array($decoded) && isset($decoded[0]['generated_text'])) {
        return $decoded[0]['generated_text'];
    }

    // Some models return array of tokens or an object — attempt to string together text fields
    if (is_array($decoded)) {
        // try to find first string value
        foreach ($decoded as $item) {
            if (is_array($item) && isset($item['generated_text'])) {
                return $item['generated_text'];
            }
            if (is_string($item)) {
                return $item;
            }
        }
    }
    // fallback to raw JSON
    return json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}

// --- Router for AJAX actions ---
$action = $_REQUEST['action'] ?? null;
if ($action) {
    switch ($action) {
        case 'send_message':
            $message = clean_text($_POST['message'] ?? '');
            if ($message === '') json_exit(['ok'=>false, 'error'=>'Empty message']);
            // Optional: Add smart recommendation logic: detect simple commands
            // Call AI
            $assistant = call_ai($message, $CONFIG);
            // Store in history
            $stmt = $mysqli->prepare("INSERT INTO chat_history (user_message, assistant_message) VALUES (?, ?)");
            $stmt->bind_param('ss', $message, $assistant);
            $stmt->execute();
            $id = $stmt->insert_id;
            $stmt->close();
            json_exit(['ok'=>true, 'id'=>$id, 'assistant'=>$assistant]);
            break;

        case 'get_history':
            $res = $mysqli->query("SELECT id, user_message, assistant_message, created_at FROM chat_history ORDER BY id DESC LIMIT 100");
            $rows = [];
            while ($r = $res->fetch_assoc()) $rows[] = $r;
            json_exit(['ok'=>true, 'history'=>$rows]);
            break;

        case 'clear_history':
            $mysqli->query("TRUNCATE TABLE chat_history");
            json_exit(['ok'=>true]);
            break;

        case 'save_response':
            $title = substr(clean_text($_POST['title'] ?? ''), 0, 255);
            $content = clean_text($_POST['content'] ?? '');
            if ($content === '') json_exit(['ok'=>false, 'error'=>'Empty content']);
            if ($title === '') $title = substr($content, 0, 60);
            $stmt = $mysqli->prepare("INSERT INTO saved_responses (title, content) VALUES (?, ?)");
            $stmt->bind_param('ss', $title, $content);
            $stmt->execute();
            $id = $stmt->insert_id;
            $stmt->close();
            json_exit(['ok'=>true,'id'=>$id]);
            break;

        case 'get_saved':
            $res = $mysqli->query("SELECT id, title, content, created_at FROM saved_responses ORDER BY id DESC");
            $rows = [];
            while ($r = $res->fetch_assoc()) $rows[] = $r;
            json_exit(['ok'=>true, 'saved'=>$rows]);
            break;

        case 'delete_saved':
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) json_exit(['ok'=>false, 'error'=>'Invalid id']);
            $stmt = $mysqli->prepare("DELETE FROM saved_responses WHERE id = ?");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            json_exit(['ok'=>true]);
            break;

        default:
            json_exit(['ok'=>false, 'error'=>'Unknown action']);
    }
    // end AJAX actions
}

// If not an AJAX action, render the HTML UI below
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width,initial-scale=1" />
<title>Mini Copilot — AI Assistant</title>
<link rel="icon" href="data:;base64,iVBORw0KGgo=">
<style>
  :root{
    --bg:#0f1724; --card:#0b1220; --muted:#98a0b3; --accent:#1fb6ff;
    --glass: rgba(255,255,255,0.03);
    color-scheme: dark;
  }
  html,body{height:100%; margin:0; font-family:Inter, ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial;}
  body{background:linear-gradient(180deg,#071024 0%, #081026 100%); display:flex; align-items:center; justify-content:center; padding:20px; color:#e6eef8;}
  .app{width:100%; max-width:1100px; display:grid; grid-template-columns: 360px 1fr; gap:20px;}
  .panel{background:var(--card); border-radius:12px; padding:18px; box-shadow: 0 6px 30px rgba(2,6,23,0.6);}
  .left{display:flex; flex-direction:column; gap:14px;}
  h1{margin:0 0 6px 0; font-size:20px;}
  p.lead{margin:0; color:var(--muted); font-size:13px;}
  .templates{display:flex; flex-direction:column; gap:8px; margin-top:6px;}
  .tpl{background:var(--glass); padding:10px; border-radius:8px; cursor:pointer; font-size:13px; color:var(--muted);}
  .tpl:hover{outline:1px solid rgba(255,255,255,0.04); color:#fff;}
  .examples{display:flex; gap:8px; flex-wrap:wrap;}
  .example{background:transparent; border:1px dashed rgba(255,255,255,0.03); padding:8px 10px; border-radius:8px; cursor:pointer; color:var(--muted); font-size:13px;}
  .example:hover{color:#fff;}
  .saved-list{max-height:320px; overflow:auto; display:flex; flex-direction:column; gap:8px; margin-top:8px;}
  .saved-item{background:rgba(255,255,255,0.02); padding:10px; border-radius:8px; display:flex; justify-content:space-between; align-items:center; gap:8px; font-size:13px;}
  .saved-item .actions{display:flex; gap:8px;}
  /* Right column */
  .chat{display:flex; flex-direction:column; height:80vh; min-height:400px;}
  .chat-header{display:flex; justify-content:space-between; align-items:center; gap:12px;}
  .chat-window{flex:1; background:linear-gradient(180deg, rgba(255,255,255,0.01), transparent); margin-top:12px; padding:16px; border-radius:10px; overflow:auto;}
  .msg{margin-bottom:14px; display:flex; gap:10px; align-items:flex-start;}
  .msg.user .bubble{background:linear-gradient(180deg,#0b1729,#071024); color:#bfe9ff; margin-left:auto;}
  .msg.assistant .bubble{background:linear-gradient(180deg,#0b1730,#071324); color:#d9f7ff;}
  .bubble{padding:12px 14px; border-radius:10px; max-width:78%; font-size:14px; line-height:1.4; box-shadow:0 4px 20px rgba(2,6,23,0.6);}
  .controls{display:flex; gap:8px; margin-top:12px;}
  textarea#input{flex:1; min-height:60px; max-height:140px; resize:vertical; padding:12px; border-radius:10px; border:1px solid rgba(255,255,255,0.04); background:transparent; color:inherit;}
  button.btn{background:var(--accent); color:#012; border:none; padding:10px 12px; border-radius:10px; cursor:pointer; font-weight:600;}
  button.ghost{background:transparent; border:1px solid rgba(255,255,255,0.04); color:var(--muted);}
  small.muted{color:var(--muted); font-size:12px;}
  /* responsive */
  @media (max-width:900px){
    .app{grid-template-columns: 1fr; max-width:900px;}
    .left{order:2;}
    .chat{order:1; height:72vh;}
  }
</style>
</head>
<body>
<div class="app">
  <div class="panel left">
    <div>
      <h1>Mini Copilot</h1>
      <p class="lead">AI assistant for text generation, coding help, and task automation. Uses a free AI provider (Hugging Face) by default.</p>
    </div>

    <div>
      <small class="muted">Task templates</small>
      <div class="templates" id="templates">
        <div class="tpl" data-prompt="Summarize the following text in 3 bullet points:\n\n[PASTE TEXT HERE]">Summarize text (3 bullets)</div>
        <div class="tpl" data-prompt="Write a professional email to [NAME] about [TOPIC]. Include 3 action items and a friendly closing.">Write an email (professional)</div>
        <div class="tpl" data-prompt="Rewrite the following paragraph to be shorter and more direct:\n\n[PASTE TEXT HERE]">Rewrite shorter</div>
        <div class="tpl" data-prompt="Generate a concise unit test in [LANGUAGE] for the following function:\n\n[PASTE CODE HERE]">Generate unit test</div>
      </div>
    </div>

    <div>
      <small class="muted">Example prompts</small>
      <div class="examples" id="examples">
        <div class="example" data-text="Help me write a friendly follow-up email after a job interview.">Follow-up email</div>
        <div class="example" data-text="Explain polymorphism in simple terms with an analogy.">Explain polymorphism</div>
        <div class="example" data-text="Create a short LinkedIn post about product updates and how it helps users.">LinkedIn post</div>
      </div>
    </div>

    <div style="margin-top:8px;">
      <small class="muted">Saved responses</small>
      <div class="saved-list" id="savedList">
        <!-- Filled dynamically -->
      </div>
      <div style="margin-top:8px; display:flex; gap:8px;">
        <button class="ghost" id="refreshSaved">Refresh</button>
        <button class="ghost" id="clearHistoryBtn">Clear history</button>
      </div>
    </div>

    <div style="margin-top:auto; font-size:12px; color:var(--muted);">
      <p style="margin:6px 0 0 0;">Provider: <strong>Hugging Face Inference</strong></p>
      <p style="margin:6px 0 0 0;">Model: <strong id="modelName"><?=htmlspecialchars($CONFIG['hf_model'])?></strong></p>
      <p style="margin:6px 0 0 0;">API key: <strong style="color:#ffdd99;"><?= $CONFIG['HF_API_KEY'] ? 'SET' : 'NOT SET' ?></strong></p>
      <p style="margin:8px 0 0 0;"><small class="muted">Tip: set HF_API_KEY in server env to use remote AI. Otherwise the app uses a local fallback assistant.</small></p>
    </div>
  </div>

  <div class="panel chat">
    <div class="chat-header">
      <div>
        <h2 style="margin:0;">Assistant</h2>
        <small class="muted">Ask anything — code, emails, summaries, ideas.</small>
      </div>
      <div style="display:flex; gap:8px; align-items:center;">
        <small class="muted">History</small>
        <button class="ghost" id="loadHistory">Load</button>
      </div>
    </div>

    <div class="chat-window" id="chatWindow" aria-live="polite">
      <!-- messages appear here -->
      <div class="msg assistant">
        <div class="bubble"><strong>Welcome!</strong><br><small class="muted">Try a template on the left or ask the assistant anything.</small></div>
      </div>
    </div>

    <div style="margin-top:12px;">
      <div style="display:flex; gap:8px; align-items:center;">
        <small class="muted">Examples:</small>
        <div style="display:flex; gap:8px;">
          <button class="ghost example" data-text="Help me write a friendly follow-up email after a job interview.">Follow-up</button>
          <button class="ghost example" data-text="Summarize the following text in 3 bullet points:\n\n[PASTE TEXT HERE]">Summarize</button>
        </div>
      </div>

      <div class="controls" style="margin-top:8px;">
        <textarea id="input" placeholder="Type your message, or pick a template..." maxlength="4000"></textarea>
        <div style="display:flex; flex-direction:column; gap:8px;">
          <button class="btn" id="sendBtn">Send</button>
          <button class="ghost" id="saveLastBtn" title="Save last assistant response">Save</button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Minimal JS for interactivity -->
<script>
const apiBase = location.pathname + '?action=';
const input = document.getElementById('input');
const sendBtn = document.getElementById('sendBtn');
const chatWindow = document.getElementById('chatWindow');
const templates = document.getElementById('templates');
const examples = document.getElementById('examples');
const savedList = document.getElementById('savedList');
const refreshSaved = document.getElementById('refreshSaved');
const clearHistoryBtn = document.getElementById('clearHistoryBtn');
const loadHistoryBtn = document.getElementById('loadHistory');
const saveLastBtn = document.getElementById('saveLastBtn');

let lastAssistant = '';
let lastUser = '';

function appendMessage(role, text) {
  const div = document.createElement('div');
  div.className = 'msg ' + (role === 'user' ? 'user' : 'assistant');
  const bubble = document.createElement('div');
  bubble.className = 'bubble';
  bubble.innerHTML = text.replace(/\n/g, '<br>');
  div.appendChild(bubble);
  chatWindow.appendChild(div);
  chatWindow.scrollTop = chatWindow.scrollHeight;
}

function sendMessage() {
  const msg = input.value.trim();
  if (!msg) return;
  appendMessage('user', escapeHtml(msg));
  input.value = '';
  sendBtn.disabled = true;
  sendBtn.textContent = 'Thinking...';
  fetch(apiBase + 'send_message', {
    method: 'POST',
    body: new URLSearchParams({message: msg})
  }).then(r => r.json()).then(data => {
    sendBtn.disabled = false;
    sendBtn.textContent = 'Send';
    if (data.ok) {
      const assistant = data.assistant || '(no response)';
      lastAssistant = assistant;
      lastUser = msg;
      appendMessage('assistant', escapeHtml(assistant));
    } else {
      appendMessage('assistant', 'Error: ' + (data.error || 'Unknown'));
    }
  }).catch(err => {
    sendBtn.disabled = false;
    sendBtn.textContent = 'Send';
    appendMessage('assistant', 'Network error: ' + err);
  });
}

sendBtn.addEventListener('click', sendMessage);
input.addEventListener('keydown', function(e){
  if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
    sendMessage();
  }
});

// Templates click inserts template into input
templates.querySelectorAll('.tpl').forEach(el => {
  el.addEventListener('click', () => {
    input.value = el.dataset.prompt;
    input.focus();
  });
});
examples.querySelectorAll('.example').forEach(el => {
  el.addEventListener('click', () => {
    input.value = el.dataset.text;
    input.focus();
  });
});

// small example buttons in chat area
document.querySelectorAll('.example.ghost').forEach(btn=>{
  btn.addEventListener('click', ()=> {
    input.value = btn.dataset.text;
    input.focus();
  });
});

// Save last assistant response to saved_responses
saveLastBtn.addEventListener('click', () => {
  if (!lastAssistant) {
    alert('No assistant response to save yet.');
    return;
  }
  const title = prompt('Enter a short title for this saved response', lastAssistant.substr(0,50));
  if (title === null) return;
  fetch(apiBase + 'save_response', {
    method:'POST',
    body: new URLSearchParams({title: title, content: lastAssistant})
  }).then(r => r.json()).then(data => {
    if (data.ok) {
      alert('Saved!');
      loadSaved();
    } else alert('Save failed: ' + (data.error || 'unknown'));
  });
});

function loadSaved() {
  savedList.innerHTML = '<small class="muted">Loading...</small>';
  fetch(apiBase + 'get_saved').then(r=>r.json()).then(data=>{
    if (!data.ok) { savedList.innerHTML = '<small class="muted">Failed to load</small>'; return; }
    const rows = data.saved;
    if (!rows.length) {
      savedList.innerHTML = '<small class="muted">No saved responses yet.</small>';
      return;
    }
    savedList.innerHTML = '';
    rows.forEach(row => {
      const item = document.createElement('div');
      item.className = 'saved-item';
      const left = document.createElement('div');
      left.style.flex='1';
      const title = document.createElement('div');
      title.style.fontWeight='600';
      title.textContent = row.title;
      const ts = document.createElement('div');
      ts.style.fontSize='12px';
      ts.style.color='var(--muted)';
      ts.textContent = row.created_at;
      left.appendChild(title);
      left.appendChild(ts);

      const actions = document.createElement('div');
      actions.className = 'actions';
      const btnLoad = document.createElement('button');
      btnLoad.className = 'ghost';
      btnLoad.textContent = 'Load';
      btnLoad.addEventListener('click', ()=> {
        input.value = row.content;
        window.scrollTo(0,0);
      });
      const btnCopy = document.createElement('button');
      btnCopy.className = 'ghost';
      btnCopy.textContent = 'Copy';
      btnCopy.addEventListener('click', ()=> {
        navigator.clipboard?.writeText(row.content).then(()=>alert('Copied to clipboard'));
      });
      const btnDel = document.createElement('button');
      btnDel.className = 'ghost';
      btnDel.textContent = 'Delete';
      btnDel.addEventListener('click', ()=> {
        if (!confirm('Delete saved response?')) return;
        fetch(apiBase + 'delete_saved', {
          method:'POST', body: new URLSearchParams({id: row.id})
        }).then(r=>r.json()).then(d=>{ if (d.ok) loadSaved(); else alert('Delete failed'); });
      });

      actions.appendChild(btnLoad);
      actions.appendChild(btnCopy);
      actions.appendChild(btnDel);
      item.appendChild(left);
      item.appendChild(actions);
      savedList.appendChild(item);
    });
  });
}

refreshSaved.addEventListener('click', loadSaved);

// History functions
loadHistoryBtn.addEventListener('click', () => {
  fetch(apiBase + 'get_history').then(r=>r.json()).then(data=>{
    if (!data.ok) { alert('Failed to load history'); return; }
    chatWindow.innerHTML = '';
    const history = data.history;
    history.reverse(); // show chronological order
    history.forEach(row => {
      appendMessage('user', escapeHtml(row.user_message));
      appendMessage('assistant', escapeHtml(row.assistant_message));
    });
  });
});

clearHistoryBtn.addEventListener('click', ()=> {
  if (!confirm('Clear entire chat history?')) return;
  fetch(apiBase + 'clear_history', {method:'POST'}).then(r=>r.json()).then(d=> {
    if (d.ok) { chatWindow.innerHTML = ''; appendMessage('assistant', '<strong>History cleared.</strong>'); }
  });
});

// small helper
function escapeHtml(s){ return String(s).replace(/[&<>"']/g, function(m){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]; }); }

window.addEventListener('load', ()=>{ loadSaved(); });
</script>
</body>
</html>
