const { app, BrowserWindow, Menu, shell, dialog, ipcMain } = require('electron');
const fs = require('fs');
const path = require('path');
let mainWindow, configWindow;
const configPath = () => path.join(app.getPath('userData'), 'settings.json');
function readConfig(){try{return JSON.parse(fs.readFileSync(configPath(),'utf8'));}catch{return {serverUrl:''};}}
function writeConfig(data){fs.mkdirSync(path.dirname(configPath()),{recursive:true});fs.writeFileSync(configPath(),JSON.stringify(data,null,2),{mode:0o600});}
function validServerUrl(value){try{const u=new URL(value);return u.protocol==='https:'||(['localhost','127.0.0.1'].includes(u.hostname)&&u.protocol==='http:');}catch{return false;}}
function attachNavigationGuards(win){
 win.webContents.setWindowOpenHandler(({url})=>{try{const t=new URL(url),c=new URL(readConfig().serverUrl);if(t.origin!==c.origin&&['https:','mailto:','tel:'].includes(t.protocol))shell.openExternal(url);}catch{}return {action:'deny'};});
 win.webContents.on('will-navigate',(event,url)=>{try{const t=new URL(url),c=new URL(readConfig().serverUrl);if(t.origin!==c.origin){event.preventDefault();if(['https:','mailto:','tel:'].includes(t.protocol))shell.openExternal(url);}}catch{event.preventDefault();}});
}
function createConfigWindow(){if(configWindow){configWindow.focus();return;}configWindow=new BrowserWindow({width:540,height:430,resizable:false,autoHideMenuBar:true,title:'Connect to your RYICHIE server',webPreferences:{preload:path.join(__dirname,'preload.js'),nodeIntegration:false,contextIsolation:true,sandbox:true}});configWindow.loadFile(path.join(__dirname,'config.html'));configWindow.on('closed',()=>configWindow=null);}
function createMenu(){Menu.setApplicationMenu(Menu.buildFromTemplate([
 {label:'File',submenu:[{label:'Reconnect / Change Server',click:()=>{if(mainWindow)mainWindow.close();createConfigWindow();}},{type:'separator'},{role:'quit',label:'Exit'}]},
 {label:'View',submenu:[{role:'reload'},{role:'forceReload'},{role:'toggleDevTools'},{type:'separator'},{role:'resetZoom'},{role:'zoomIn'},{role:'zoomOut'},{role:'togglefullscreen'}]},
 {label:'Help',submenu:[{label:'About RYICHIE BULK MESSENGER',click:()=>dialog.showMessageBox({type:'info',title:'About',message:'RYICHIE BULK MESSENGER',detail:'Windows desktop client for your hosted RYICHIE messaging platform.'})},{label:'Open server in browser',click:()=>{const c=readConfig();if(validServerUrl(c.serverUrl))shell.openExternal(c.serverUrl);}}]}
]));}
function createMainWindow(){const cfg=readConfig();if(!validServerUrl(cfg.serverUrl))return createConfigWindow();mainWindow=new BrowserWindow({width:1440,height:900,minWidth:1024,minHeight:680,show:false,backgroundColor:'#0b1220',webPreferences:{preload:path.join(__dirname,'preload.js'),nodeIntegration:false,contextIsolation:true,sandbox:true}});attachNavigationGuards(mainWindow);mainWindow.once('ready-to-show',()=>mainWindow.show());mainWindow.on('closed',()=>mainWindow=null);mainWindow.loadURL(cfg.serverUrl);createMenu();}
app.whenReady().then(()=>{app.setAppUserModelId('com.ryichietech.bulkmessenger');createMainWindow();app.on('activate',()=>{if(BrowserWindow.getAllWindows().length===0)createMainWindow();});});
app.on('window-all-closed',()=>{if(process.platform!=='darwin')app.quit();});
ipcMain.handle('settings:get',()=>readConfig());
ipcMain.handle('settings:save',async(_event,value)=>{if(!value||typeof value.serverUrl!=='string'||!validServerUrl(value.serverUrl.trim()))return {ok:false,error:'Enter a valid HTTPS server address (HTTP is allowed only for localhost).'};const serverUrl=value.serverUrl.trim().replace(/\/+$/,'');writeConfig({serverUrl});if(configWindow)configWindow.close();if(mainWindow)mainWindow.close();createMainWindow();return {ok:true};});
