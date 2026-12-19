require('dotenv').config();
const express = require('express');
const midtransClient = require('midtrans-client');
const Database = require('better-sqlite3');
const path = require('path');
const crypto = require('crypto');

const app = express();
const PORT = process.env.PORT || 3000;
const db = new Database(path.join(__dirname, 'data.sqlite'));
db.pragma('journal_mode = WAL');
db.exec(`
CREATE TABLE IF NOT EXISTS orders (
  order_code TEXT PRIMARY KEY,
  customer_name TEXT NOT NULL,
  address TEXT,
  items_json TEXT NOT NULL,
  gross_amount INTEGER NOT NULL,
  status TEXT NOT NULL DEFAULT 'pending',
  payment_type TEXT,
  transaction_id TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
)`);

app.use(express.json({limit:'1mb'}));
app.use(express.urlencoded({extended:false}));
app.use(express.static(path.join(__dirname,'public')));

const snap = new midtransClient.Snap({
  isProduction: false,
  serverKey: process.env.MIDTRANS_SERVER_KEY || '',
  clientKey: process.env.MIDTRANS_CLIENT_KEY || ''
});
const products = {
 'Pisang Ambon':18000,'Apel Fuji':38000,'Anggur Merah':65000,'Jeruk Mandarin':30000,
 'Semangka Merah':9000,'Melon Hijau':14000,'Stroberi':85000,'Mangga Harum Manis':25000,
 'Nanas Madu':12000,'Pir Century':42000,'Jeruk Lokal':16000,'Pepaya California':11000
};
const rupiah = n => Number.isSafeInteger(n) && n > 0;
app.get('/api/config',(req,res)=>{
  if(!process.env.MIDTRANS_CLIENT_KEY) return res.status(503).json({error:'MIDTRANS_CLIENT_KEY belum diatur'});
  res.json({clientKey:process.env.MIDTRANS_CLIENT_KEY});
});
app.post('/api/pay',async(req,res)=>{
 try {
  if(!process.env.MIDTRANS_SERVER_KEY || !process.env.MIDTRANS_CLIENT_KEY)
    return res.status(503).json({error:'Kunci Midtrans Sandbox belum diatur di file .env'});
  const {name,address,items}=req.body||{};
  if(typeof name!=='string'||!name.trim()||!Array.isArray(items)||!items.length)
    return res.status(400).json({error:'Nama dan daftar belanja wajib diisi'});
  if(items.length>30) return res.status(400).json({error:'Terlalu banyak jenis produk'});
  let normalized=[],gross=0;
  for(const it of items){
    const price=products[it.name],qty=Number(it.qty);
    if(!price||!Number.isInteger(qty)||qty<1||qty>1000)
      return res.status(400).json({error:'Data produk atau jumlah tidak valid'});
    normalized.push({name:it.name,qty,price});gross+=price*qty;
  }
  if(!rupiah(gross)||gross>100000000) return res.status(400).json({error:'Total transaksi tidak valid'});
  const orderCode='ELVI-'+Date.now()+'-'+crypto.randomBytes(3).toString('hex').toUpperCase();
  const now=new Date().toISOString();
  const parameter={
   transaction_details:{order_id:orderCode,gross_amount:gross},
   item_details:normalized.map(i=>({id:i.name.toLowerCase().replace(/[^a-z0-9]+/g,'-'),price:i.price,quantity:i.qty,name:i.name})),
   customer_details:{first_name:name.trim().slice(0,50),billing_address:{address:(address||'').toString().slice(0,200)}},
   callbacks:{finish:`${req.protocol}://${req.get('host')}/?payment=finish`}
  };
  const transaction=await snap.createTransaction(parameter);
  db.prepare(`INSERT INTO orders(order_code,customer_name,address,items_json,gross_amount,status,created_at,updated_at)
    VALUES(?,?,?,?,?,'pending',?,?)`).run(orderCode,name.trim(),(address||'').toString(),JSON.stringify(normalized),gross,now,now);
  res.json({token:transaction.token,orderCode});
 } catch(e){console.error('Midtrans create error:',e.message);res.status(502).json({error:'Gagal membuat transaksi Midtrans Sandbox'});}
});
app.post('/api/check/:orderCode',async(req,res)=>{
 try{
  const code=String(req.params.orderCode||'');
  const order=db.prepare('SELECT * FROM orders WHERE order_code=?').get(code);
  if(!order)return res.status(404).json({status:'not_found'});
  const status=await snap.transaction.status(code);
  let mapped='pending';
  if(status.transaction_status==='settlement'||status.transaction_status==='capture')mapped='paid';
  else if(status.transaction_status==='expire')mapped='expired';
  else if(status.transaction_status==='cancel'||status.transaction_status==='deny')mapped='failed';
  else if(status.transaction_status==='refund'||status.transaction_status==='partial_refund')mapped='refunded';
  db.prepare('UPDATE orders SET status=?,payment_type=?,transaction_id=?,updated_at=? WHERE order_code=?')
    .run(mapped,status.payment_type||null,status.transaction_id||null,new Date().toISOString(),code);
  res.json({status:mapped});
 }catch(e){console.error('Midtrans status error:',e.message);res.status(502).json({status:'unknown',error:'Tidak dapat memeriksa status transaksi'});}
});
app.post('/api/midtrans/notification',async(req,res)=>{
 try{
  const n=req.body||{};
  const expected=crypto.createHash('sha512').update(`${n.order_id}${n.status_code}${n.gross_amount}${process.env.MIDTRANS_SERVER_KEY||''}`).digest('hex');
  if(!n.signature_key||expected!==n.signature_key)return res.status(403).send('Invalid signature');
  let status='pending';
  if(n.transaction_status==='settlement'||n.transaction_status==='capture')status='paid';
  else if(n.transaction_status==='expire')status='expired';
  else if(n.transaction_status==='cancel'||n.transaction_status==='deny')status='failed';
  else if(n.transaction_status==='refund'||n.transaction_status==='partial_refund')status='refunded';
  db.prepare('UPDATE orders SET status=?,payment_type=?,transaction_id=?,updated_at=? WHERE order_code=?')
   .run(status,n.payment_type||null,n.transaction_id||null,new Date().toISOString(),n.order_id);
  res.json({received:true});
 }catch(e){res.status(500).json({error:'Notification error'});}
});
app.get('/api/orders',(req,res)=>{
 const rows=db.prepare('SELECT order_code,customer_name,address,items_json,gross_amount,status,payment_type,created_at FROM orders ORDER BY created_at DESC LIMIT 500').all();
 res.json(rows.map(o=>({...o,items:JSON.parse(o.items_json)})));
});
app.listen(PORT,()=>console.log(`Buah Segar Ibu Elvi berjalan di http://localhost:${PORT}`));
