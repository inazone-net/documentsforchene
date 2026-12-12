/**
 * 練習録音アップローダー：Google 側（Google Apps Script）
 *
 * さくらのサーバーから呼ばれて、次のことをします。
 *   - createUpload   : Google ドライブの保存フォルダに「再開可能アップロード」の受け口を作る
 *                      （音声本体はさくらから直接 Drive に送られるので、GAS の 50MB 制限にかからない）
 *   - rename         : 番号の振り直しに合わせて Drive 上のファイル名・ドキュメントの見出しを変える
 *   - appendAnalysis : Gemini の分析結果を「分析まとめ」ドキュメントに追記する
 *   - trash          : 削除された録音を Drive のゴミ箱へ
 *
 * 最初に一度だけ setup() を実行してください（保存フォルダ・ドキュメント・合言葉を作ります）。
 */

function setup() {
  const props = PropertiesService.getScriptProperties();
  let folderId = props.getProperty('FOLDER_ID');
  if (!folderId) {
    folderId = DriveApp.createFolder('練習録音').getId();
    props.setProperty('FOLDER_ID', folderId);
  }
  let docId = props.getProperty('DOC_ID');
  if (!docId) {
    const doc = DocumentApp.create('練習録音 分析まとめ');
    doc.getBody().appendParagraph('練習録音の分析結果がここに追記されていきます。')
      .setHeading(DocumentApp.ParagraphHeading.NORMAL);
    doc.saveAndClose();
    docId = doc.getId();
    DriveApp.getFileById(docId).moveTo(DriveApp.getFolderById(folderId));
    props.setProperty('DOC_ID', docId);
  }
  let secret = props.getProperty('SECRET');
  if (!secret) {
    secret = Utilities.getUuid().replace(/-/g, '') + Utilities.getUuid().replace(/-/g, '');
    props.setProperty('SECRET', secret);
  }
  Logger.log('保存フォルダ: https://drive.google.com/drive/folders/' + folderId);
  Logger.log('分析まとめ  : https://docs.google.com/document/d/' + docId + '/edit');
  Logger.log('gas_secret（さくらの config.php に貼る）: ' + secret);
}

function doGet() {
  return ContentService.createTextOutput('OK（練習録音アップローダー）');
}

function doPost(e) {
  let req;
  try {
    req = JSON.parse(e.postData.contents);
  } catch (err) {
    return json_({ error: 'JSON が読めません' });
  }
  const props = PropertiesService.getScriptProperties();
  const secret = props.getProperty('SECRET');
  if (!secret || req.secret !== secret) {
    return json_({ error: '合言葉（secret）が違います' });
  }
  try {
    switch (req.action) {
      case 'ping':
        return json_({ ok: true });
      case 'createUpload':
        return json_(createUpload_(req, props));
      case 'rename':
        return json_(rename_(req, props));
      case 'appendAnalysis':
        return json_(appendAnalysis_(req, props));
      case 'trash':
        DriveApp.getFileById(req.fileId).setTrashed(true);
        return json_({ ok: true });
      default:
        return json_({ error: '不明な操作: ' + req.action });
    }
  } catch (err) {
    return json_({ error: String(err && err.message || err) });
  }
}

function createUpload_(req, props) {
  const res = UrlFetchApp.fetch(
    'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&supportsAllDrives=true', {
      method: 'post',
      contentType: 'application/json; charset=UTF-8',
      headers: {
        Authorization: 'Bearer ' + ScriptApp.getOAuthToken(),
        'X-Upload-Content-Type': req.mimeType,
        'X-Upload-Content-Length': String(req.size),
      },
      payload: JSON.stringify({ name: req.name, parents: [props.getProperty('FOLDER_ID')] }),
      muteHttpExceptions: true,
    });
  const headers = res.getHeaders();
  const url = headers.Location || headers.location;
  if (res.getResponseCode() !== 200 || !url) {
    throw new Error('Drive の受け口を作れませんでした: ' + res.getContentText().slice(0, 300));
  }
  return { uploadUrl: url };
}

function rename_(req, props) {
  if (req.fileId) {
    DriveApp.getFileById(req.fileId).setName(req.newName);
  }
  if (req.heading && req.recordId) {
    withDoc_(props, function (doc) {
      doc.getNamedRanges('rec_' + req.recordId).forEach(function (nr) {
        nr.getRange().getRangeElements().forEach(function (el) {
          const p = el.getElement();
          if (p.getType() === DocumentApp.ElementType.PARAGRAPH) {
            p.asParagraph().setText(req.heading);
          }
        });
      });
    });
  }
  return { ok: true };
}

function appendAnalysis_(req, props) {
  const docId = props.getProperty('DOC_ID');
  withDoc_(props, function (doc) {
    const body = doc.getBody();
    body.appendHorizontalRule();
    const h = body.appendParagraph(req.heading).setHeading(DocumentApp.ParagraphHeading.HEADING2);
    doc.addNamedRange('rec_' + req.recordId, doc.newRange().addElement(h).build());

    const info = body.appendParagraph('');
    info.appendText('分析日時: ' + Utilities.formatDate(new Date(), 'Asia/Tokyo', 'yyyy/MM/dd HH:mm') + '　');
    if (req.fileId) {
      info.appendText('音声ファイル').setLinkUrl('https://drive.google.com/file/d/' + req.fileId + '/view');
    }
    info.setHeading(DocumentApp.ParagraphHeading.NORMAL);

    appendMarkdown_(body, req.text);
  });
  return { ok: true, docUrl: 'https://docs.google.com/document/d/' + docId + '/edit' };
}

/** Gemini の出力（簡単な Markdown）を見出し・箇条書き付きでドキュメントに書く */
function appendMarkdown_(body, text) {
  const H = DocumentApp.ParagraphHeading;
  String(text).split(/\r?\n/).forEach(function (line) {
    if (!line.trim()) return;
    const clean = function (s) { return s.replace(/\*\*(.+?)\*\*/g, '$1').replace(/`/g, ''); };
    let m;
    if ((m = line.match(/^(#{1,6})\s+(.*)$/))) {
      body.appendParagraph(clean(m[2])).setHeading(m[1].length <= 2 ? H.HEADING3 : H.HEADING4);
    } else if ((m = line.match(/^(\s*)(?:[-*・]|\d+[.)])\s+(.*)$/))) {
      body.appendListItem(clean(m[2])).setNestingLevel(Math.min(Math.floor(m[1].length / 2), 3))
        .setGlyphType(DocumentApp.GlyphType.BULLET);
    } else {
      body.appendParagraph(clean(line)).setHeading(H.NORMAL);
    }
  });
}

function withDoc_(props, fn) {
  const lock = LockService.getScriptLock();
  lock.waitLock(30000);
  try {
    const doc = DocumentApp.openById(props.getProperty('DOC_ID'));
    fn(doc);
    doc.saveAndClose();
  } finally {
    lock.releaseLock();
  }
}

function json_(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj)).setMimeType(ContentService.MimeType.JSON);
}
