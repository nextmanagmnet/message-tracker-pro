import { lazy } from "react";
import { Route, Routes } from "react-router-dom";

const Customers = lazy(() => import("./Customers"));
const Plans = lazy(() => import("./Plans"));

// Every admin page is a route here, under /admin.
const AdminRoutes = () => (
  <Routes>
    <Route index element={<Customers />} />
    <Route path="plans" element={<Plans />} />
  </Routes>
);

export default AdminRoutes;
